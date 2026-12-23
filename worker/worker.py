"""Worker dịch DeftBlock: lấy việc từ server, dịch bằng Qwen 3 (Ollama, máy này), gửi kết quả về.

Cấu hình: ~/.config/deftblock/worker.json  {"url": "https://example.com", "token": "..."}
          Tuỳ chọn theo máy: "only": ["data"] (chỉ nhận các loại việc này), "model": "qwen3:14b",
          "num_ctx": 8192. Token và file này lấy ở trang quản trị "Máy dịch AI" (mỗi máy một token).
Chạy:     python3 worker.py            (vòng lặp mãi, launchd giữ chạy nền)
          python3 worker.py --once     (làm hết việc đang có rồi thoát)
Log:      ~/Library/Logs/deftblock-worker.log
"""
from __future__ import annotations

import json
import logging
import os
import platform
import random
import re
import ssl
import sys
import threading
import time
from contextlib import contextmanager
import urllib.error
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import translator as t  # noqa: E402

CONFIG = os.path.expanduser(os.environ.get("DB_WORKER_CONFIG") or "~/.config/deftblock/worker.json")  # máy Claude: worker-claude.json
LOG = os.path.expanduser(os.environ.get("DB_WORKER_LOG") or "~/Library/Logs/deftblock-worker.log")
VERSION = "2026.12.22a"
# Lịch sử thay đổi (giữ mỗi dòng ngắn: Python 3.9 trên Mac mini báo lỗi "Non-UTF-8 code" với dòng rất dài có chữ có dấu)
# 12/19c: tính sẵn số tiền tỷ/triệu theo ngôn ngữ đích; thêm cụm hay dịch sai (soát tay 25 bài); tự sửa tiêu đề ja.
# 12/18c: dịch từ khoá chính trước, dặn dùng đúng cụm đó ở mô tả, đoạn đầu, tiêu đề phụ.
# 12/18b: dịch từ khoá chính Rank Math (focus_kw) theo cụm trong tiêu đề bản dịch.
# 12/18a: chặn bản dịch lẫn lời báo lỗi dạng ['...']; chuỗi có %s rơi thẻ thì dịch lại với số tạm.
# 12/18a: cặp thẻ gN bị rơi mà chữ bên trong còn đúng một lần: bọc thẻ lại (giữ link).
# 12/15h: chữ mượn tiếng Pháp (raison d'être, rôle…) không tính là tiếng Việt sót.
# 12/16a: tên lạ (chưa duyệt) ở zh/ja/ko/ru thành ràng buộc mềm (tự sửa phiên âm, không đánh hỏng bài); bỏ địa danh
#         (County, City…) và tách "St. Louis"; thử lại vì tên nhắc đủ mọi tên bắt buộc và đúng thẻ khoá bị mất; sót chữ
#         Hán/kana/Hàn/Kirin/tiếng Việt: hỏi riêng nghĩa từng cụm rồi thay đúng chỗ thay vì dịch lại cả đoạn.
# 12/15g: zh/zh-tw/ja/ko/ru: tên riêng chữ Latin chưa duyệt bắt buộc giữ chữ gốc; tên bị viết khác thì hỏi model
# chuỗi nào là tên đó rồi thay bằng cách viết bắt buộc (giữ nguyên câu), khoá tên bằng thẻ chỉ là bước cuối.
# 12/15f: tên bản địa tải từ máy chủ (/local-names -> local_names.json, đè entities.json) mỗi 6 giờ; tên riêng chữ
# Latin mới gặp gửi /names-seen mỗi 10 phút (máy chủ tra Wikipedia, người duyệt ở trang Tên bản địa).
# 12/15e: entities.json thêm 73 tên người / công ty / tổ chức với tên bản địa chuẩn (tra Wikipedia, soát tay);
# tên ngoài bảng giữ chữ gốc; thêm Upbit, Bithumb (ko).
# 12/15d: tên coin / sàn lớn viết theo tên bản địa chuẩn (LOCAL_NAMES: 比特币, ビットコイン, 비트코인, биткоин…),
# chỉ nhận đúng tên trong bảng hoặc chữ gốc; tên khác giữ chữ Latin; câu dịch thiếu dấu chấm cuối thì thêm lại.
# 12/15c: nhớ đoạn đã dịch đạt (~/.cache/deftblock-worker): việc lỗi / bị trả lại chỉ dịch lại đoạn sai;
# kiểm tra chữ viết (lẫn chữ Hán…, thiếu chữ đích) và số dòng ngay từng đoạn như máy chủ; Fed, số kèm đơn vị
# (160-bit, 6.000MW) không còn bắt chép nguyên; máy kiểm tra chia đôi lô khi JSON hỏng.
# 12/14f: names.json tự cập nhật mỗi ngày từ máy chủ (/names). 12/14e: tên coin, token, sàn giữ nguyên chữ gốc ở
# mọi ngôn ngữ (names.json + entities.json). 12/14d: hết việc thì chờ lâu dần 30 → 180 giây (đỡ tải máy chủ).
# 12/14c: giữ đúng mức độ của nhận định (nhất là tiêu đề), không thêm giải thích thuật ngữ, "Ông Lee" gọi theo
# cách báo nước đó gọi và thống nhất cả bài, tiêu đề viết hoa chữ đầu (es/pt/fr), bước biên tập chặt hơn (dài
# hơn 15% bản dịch thì bỏ). 12/14b: 12/14b: prompt văn phong báo bản xứ theo từng ngôn ngữ (STYLE), thuật ngữ
# thị trường bổ sung và chỉ gửi thuật ngữ có trong bản gốc, số lớn của bản gốc phải còn trong bản dịch chữ
# Latin/Kirin; máy Claude: được viết lại câu tự do + bước biên tập lại đoạn văn (POLISH). 12/14a: 12/14a: câu
# ngắn trả nguyên văn tiếng Việt (vd. tiêu đề phụ 39 ký tự) bị coi là chưa dịch. 12/13c: lỗi của máy (mất đăng
# nhập API, hết tiền) trả việc không tính lượt thử và nghỉ 5 phút; máy Claude chỉ dùng API key (không dùng
# OAuth). 12/13b: bỏ hẳn hội thoại mẫu (model từng chép câu mẫu vào tên thẻ). 12/13a: tên thẻ viết tắt in hoa
# giữ nguyên; nhãn ngắn không được dịch thành cả câu. 13e: từ Thổ "çevirip" không còn bị coi là lộ lời nhắc;
# thuật ngữ Việt chỉ gửi khi bản gốc tiếng Việt (mô tả gốc tiếng Anh từng bị dịch sang tiếng Việt); ngày tháng
# so khớp theo số + tên tháng (không bắt nguyên chuỗi); log ghi lý do máy chủ trả lại bản dịch. 13d: 13d: tắt
# giữa chừng thì trả việc về hàng đợi ngay; không tách câu sau số thứ tự "1."; bỏ báo nhầm "перевод" (chuyển
# tiền). 13c: dịch theo mảng câu (đúng số câu), ngày/giờ/tên/mã bắt buộc viết đúng (entities.json), nhiệt độ 0 +
# seed, lần thử cuối vẫn qua kiểm tra nội dung. 13b: dịch trung thành (giữ mã/tên có số, không bỏ sót, độ dài
# hợp lý); máy kiểm tra soát kỹ thêm/bớt/đổi tên, lô nhỏ hơn. 13a: chỉ dịch, không thêm chữ (không thêm năm,
# link, câu trả lời; không lặp; ja phải có kana; không lộ lời nhắc). 12a: tên riêng tiếng Việt chép từ bản gốc
# không tính là dịch sót; bản gốc một đoạn thì nối các dòng model tự tách; f: vòng chính gặp việc chuỗi giao
# diện thì nhận tiếp cả lô (đỡ một vòng gọi mạng mỗi chuỗi); e: thêm zh-tw, es, pt, ru, tr, de, fr; kiểm tra
# tiếng Việt sót theo ngôn ngữ; d: review, dịch lại theo góp ý
IDLE_SLEEP = 30      # không có việc: chờ 30 giây, hết việc liên tiếp thì chờ lâu dần tới IDLE_MAX
IDLE_MAX = 180       # máy Claude có 32 tiến trình: trung bình vẫn có tiến trình hỏi việc mỗi vài giây
ERROR_SLEEP = 60     # lỗi mạng / Ollama chưa chạy: chờ 60 giây
EXTEND_EVERY = 300   # đang dịch: 5 phút gia hạn việc một lần (máy chủ trả việc về hàng đợi sau 30 phút)
PROGRESS_EVERY = 10  # đang dịch: 10 giây báo tiến độ một lần (trang "Máy dịch AI" hiện gần realtime)
MACHINE_PAUSE = 300  # lỗi của máy (mất đăng nhập API, hết tiền…): trả việc, nghỉ 5 phút rồi thử lại
SKIP_MAX = 3         # máy chủ cũ trả việc "skip" (chờ bản en): hỏi lại ngay tối đa 3 lần liên tiếp rồi mới ngủ

logging.basicConfig(filename=LOG, level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")

def http_reason(e) -> str:
    """Lý do máy chủ từ chối kết quả (thân JSON {message}), để log ghi rõ chứ không chỉ mã HTTP."""
    try:
        body = e.read().decode("utf-8", "replace")
        return str(json.loads(body).get("message") or body)[:200]
    except Exception:  # noqa: BLE001
        return ""

log = logging.getLogger("worker")
if sys.stdout.isatty():
    log.addHandler(logging.StreamHandler(sys.stdout))


def load_config() -> dict:
    with open(CONFIG, encoding="utf-8") as f:
        c = json.load(f)
    c["url"] = c["url"].rstrip("/") + "/wp-json/deftblock-tr/v1"
    if c.get("model"):
        t.MODEL = c["model"]
    if c.get("num_ctx"):
        t.NUM_CTX = int(c["num_ctx"])
    # Dịch gọn (lean.py): cả bài một lần gọi, không biên tập lại. Mặc định bật cho máy Claude (API trả theo token)
    t.LEAN = bool(c.get("lean", c.get("engine") == "claude"))
    t.POLISH = bool(c.get("polish", c.get("engine") == "claude" and not t.LEAN))  # bước biên tập lại
    # Máy Qwen: đoạn dịch hỏng hết lượt thì Claude sửa riêng đoạn đó và ghi nhớ cách sửa (translator.FIX_CHAT).
    # Cần API key (~/.config/deftblock/anthropic.key); tắt bằng "claude_fix": false
    t.FIX_CHAT = None
    if c.get("engine") != "claude" and c.get("claude_fix", True):
        try:
            import claude_engine  # noqa: PLC0415
            if claude_engine.api_key(c):
                t.FIX_CHAT = claude_engine.fix_chat
        except Exception:  # noqa: BLE001 - thiếu thư viện anthropic: dịch như cũ
            t.FIX_CHAT = None
    only = c.get("only") or []
    c["only"] = [x.strip() for x in (only.split(",") if isinstance(only, str) else only) if x.strip()]
    return c


OLLAMA_OK = None  # lần kiểm tra Ollama gần nhất, gửi kèm thông tin máy


def _ram_gb():
    try:
        return round(os.sysconf("SC_PAGE_SIZE") * os.sysconf("SC_PHYS_PAGES") / 2**30)
    except (ValueError, OSError, AttributeError):
        return None


def worker_info(cfg: dict) -> str:
    """Header X-DB-Worker-Info: trang "Máy dịch AI" hiện tên máy, model, Ollama có chạy không."""
    info = {"host": platform.node().split(".")[0], "model": t.MODEL, "ctx": t.NUM_CTX, "ver": VERSION, "caps": (cfg.get("caps") or ["review", "feedback", "verify"]) + ["src"],  # src: hiểu bản gốc không phải tiếng Việt (data.from)
            "only": cfg.get("only") or [], "ram_gb": _ram_gb(), "os": f"macOS {platform.mac_ver()[0]}" if platform.mac_ver()[0] else platform.system()}
    if OLLAMA_OK is not None:
        info["ollama"] = OLLAMA_OK
    return json.dumps(info)  # ensure_ascii: header chỉ chứa ASCII


def _ssl_context():
    """Python cài từ python.org không có sẵn CA gốc: dùng certifi nếu có, không thì bộ CA của macOS."""
    try:
        import certifi
        return ssl.create_default_context(cafile=certifi.where())
    except ImportError:
        pass
    for f in ("/etc/ssl/cert.pem", "/opt/homebrew/etc/ca-certificates/cert.pem"):
        if os.path.exists(f):
            return ssl.create_default_context(cafile=f)
    return ssl.create_default_context()


SSL = _ssl_context()


def api(cfg: dict, method: str, path: str, body: dict | None = None, timeout: int = 60):
    req = urllib.request.Request(
        cfg["url"] + path,
        data=json.dumps(body).encode() if body is not None else None,
        method=method,
        headers={"Content-Type": "application/json", "X-DB-Token": cfg["token"], "User-Agent": "DeftBlock-Translate-Worker",
                 "X-DB-Worker-Info": worker_info(cfg)},
    )
    # Mất mạng / lỗi DNS thoáng qua (Wi-Fi chập chờn): thử lại sau 3, 8, 20 giây thay vì báo lỗi ngay.
    # Chỉ lỗi kết nối (URLError không phải HTTPError): máy chủ đã trả mã lỗi thì không gửi lại.
    for wait in (3, 8, 20, None):
        try:
            with urllib.request.urlopen(req, timeout=timeout, context=SSL) as r:
                return json.loads(r.read() or b"{}")
        except urllib.error.HTTPError:
            raise
        except (urllib.error.URLError, ConnectionError) as e:
            if wait is None:
                raise
            log.info("mạng lỗi (%s), thử lại sau %ds", getattr(e, "reason", e), wait)
            time.sleep(wait)


# ---------- Tên coin, token, sàn giữ nguyên (names.json) ----------
NAMES_EVERY = 24 * 3600
NAMES_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "names.json")
_VI_CHARS = re.compile(r"[ăâđêôơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹàáãèéìíòóõùúý]", re.I)
# Tên trùng từ thường: không khoá (model dịch như chữ thường), trừ coin lớn trong FAMOUS
_NAMES_STOP = {"the", "token", "coin", "gold", "silver", "dollar", "euro", "bank", "fund", "trust", "index", "stock", "market",
               "data", "cloud", "ai", "gas", "pay", "cash", "one", "world", "global", "network", "protocol", "finance", "swap",
               "exchange", "chain", "bridge", "vision", "genius", "sonic", "fluid", "ritual", "plasma", "shuffle", "soon", "fight",
               "ultima", "kite", "orca", "immutable", "compound"}
_NAMES_FAMOUS = {"Compound", "Optimism", "Sonic", "Immutable", "Plasma", "Bonk", "Pendle", "Monad", "Kite", "Orca", "Toncoin",
                 "Linea", "Helium", "Venus", "Aztec", "Ontology", "Lombard", "Nexus", "Turbo", "Mango", "Velo", "Cortex", "Hydration"}
_NAMES_ALWAYS = {"Bitcoin", "Ethereum", "Solana", "Binance", "Coinbase", "Bybit", "OKX", "Kraken", "Bitget", "Upbit", "Bithumb",
                 "HTX", "KuCoin", "Hyperliquid", "Uniswap", "Toncoin", "yearn.finance", "io.net", "peaq", "aelf"}


def _english_words() -> set:
    try:
        with open("/usr/share/dict/words", encoding="utf-8", errors="ignore") as f:
            return {w.strip().lower() for w in f}
    except OSError:
        return set()


def filter_names(raw: list) -> list:
    """[tên, loại, hạng] từ máy chủ -> tên giữ nguyên chữ gốc. Bỏ tên có chữ Việt, quá dài, và tên trùng từ tiếng Anh
    thông dụng (trừ coin top 400), để chữ thường trong câu không bị khoá như tên riêng."""
    words = _english_words()
    keep = set()
    for item in raw:
        try:
            n, kind, rk = str(item[0]).strip().replace("\u200b", ""), str(item[1]), int(item[2] or 0)
        except (IndexError, TypeError, ValueError):
            continue
        if len(n) < 2 or len(n) > 60 or _VI_CHARS.search(n) or not re.search(r"[A-Za-z]{2}", n) or len(n.split()) > 5:
            continue
        lw, caps, camel = n.lower(), n.isupper(), bool(re.match(r"^[a-z]+[A-Z0-9]", n))
        if not (re.match(r"[A-Z0-9]", n) or camel or (kind == "coin" and rk <= 300)):
            continue
        if n in _NAMES_FAMOUS:
            keep.add(n)
            continue
        if lw in _NAMES_STOP or (len(n) < 3 and not caps):
            continue
        if " " not in n and not caps and lw in words and not (kind == "coin" and rk <= 400):
            continue
        keep.add(n)
        m = re.match(r"^(.+?) (Exchange|Pro|Global|Spot|Futures|DEX|Swap)$", n)
        if m and len(m.group(1)) >= 4 and m.group(1).lower() not in words:
            keep.add(m.group(1))
    keep |= _NAMES_ALWAYS
    keep -= {"MX", "AI"}
    return sorted(keep)


def refresh_names(cfg: dict, force: bool = False) -> bool:
    """Mỗi ngày: tải danh sách tên từ máy chủ, lọc, ghi names.json (ghi tạm rồi đổi tên: các tiến trình khác không đọc file dở)
    và nạp lại vào bộ dịch. Lỗi mạng / danh sách quá ngắn: giữ file cũ."""
    try:
        if not force and time.time() - os.path.getmtime(NAMES_FILE) < NAMES_EVERY:
            return False
    except OSError:
        pass
    try:
        raw = api(cfg, "GET", "/names", timeout=60).get("names", [])
        names = filter_names(raw)
        if len(names) < 300:
            log.warning("danh sách tên chỉ có %d mục, giữ names.json cũ", len(names))
            os.utime(NAMES_FILE, None) if os.path.exists(NAMES_FILE) else None
            return False
        tmp = f"{NAMES_FILE}.{os.getpid()}.tmp"
        with open(tmp, "w", encoding="utf-8") as f:
            json.dump({"_ghi_chu": "Tên coin, token, sàn giữ nguyên chữ gốc ở mọi ngôn ngữ (như mục rỗng {} trong entities.json). "
                       "Worker tự tải từ máy chủ (/names) và lọc mỗi ngày; đừng sửa tay.", "updated": int(time.time()),
                       "names": names}, f, ensure_ascii=False, indent=0)
        os.replace(tmp, NAMES_FILE)
        log.info("đã cập nhật names.json: %d tên", len(names))
        return True
    except Exception as e:  # noqa: BLE001 — không để việc này làm dừng worker
        log.warning("không cập nhật được names.json: %s", e)
        return False


_NAMES_MTIME = [0.0]


# ---------- Tên bản địa chuẩn (local_names.json, máy chủ /local-names) và tên mới gặp (/names-seen) ----------
LOCAL_FILE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "local_names.json")
LOCAL_EVERY = 6 * 3600  # duyệt tên ở trang "Tên bản địa" thì vài giờ sau máy dịch dùng
SEEN_EVERY = 600


def refresh_local(cfg: dict, force: bool = False) -> bool:
    try:
        if not force and time.time() - os.path.getmtime(LOCAL_FILE) < LOCAL_EVERY:
            return False
    except OSError:
        pass
    try:
        r = api(cfg, "GET", "/local-names", timeout=60)
        names = r.get("names") or {}
        if not isinstance(names, dict) or len(names) < 20:
            log.warning("danh sách tên bản địa chỉ có %d mục, giữ file cũ", len(names) if isinstance(names, dict) else 0)
            os.utime(LOCAL_FILE, None) if os.path.exists(LOCAL_FILE) else None
            return False
        tmp = f"{LOCAL_FILE}.{os.getpid()}.tmp"
        with open(tmp, "w", encoding="utf-8") as f:
            json.dump({"_ghi_chu": "Tên bản địa chuẩn (máy chủ: trang Máy dịch AI → Tên bản địa + keyword liên kết nội bộ). "
                       "Worker tự tải; đừng sửa tay, sửa trên trang quản trị.", "updated": int(time.time()), "names": names},
                      f, ensure_ascii=False, indent=0)
        os.replace(tmp, LOCAL_FILE)
        log.info("đã cập nhật local_names.json: %d tên", len(names))
        return True
    except Exception as e:  # noqa: BLE001
        log.warning("không cập nhật được local_names.json: %s", e)
        return False


def send_seen(cfg: dict) -> None:
    """Gửi tên riêng mới gặp (chưa có trong danh sách) về máy chủ; lỗi thì giữ lại gửi lần sau."""
    if not t.SEEN:
        return
    batch = dict(sorted(t.SEEN.items(), key=lambda x: -x[1])[:300])
    try:
        api(cfg, "POST", "/names-seen", {"names": batch}, timeout=30)
        for k in batch:
            t.SEEN.pop(k, None)
    except Exception as e:  # noqa: BLE001
        log.warning("không gửi được tên mới: %s", e)


_LOCAL_MTIME = [0.0]


def reload_names():
    try:
        lm = os.path.getmtime(LOCAL_FILE)
    except OSError:
        lm = 0.0
    if lm != _LOCAL_MTIME[0]:
        if _LOCAL_MTIME[0]:
            t._ENT = None
            t._LOCK_RE = None
        _LOCAL_MTIME[0] = lm
    try:
        m = os.path.getmtime(NAMES_FILE)
    except OSError:
        return
    if m != _NAMES_MTIME[0]:
        if _NAMES_MTIME[0]:
            t._ENT = None
            t._LOCK_RE = None
        _NAMES_MTIME[0] = m


def ollama_ready() -> bool:
    global OLLAMA_OK
    try:
        with urllib.request.urlopen("http://127.0.0.1:11434/api/tags", timeout=5) as r:
            OLLAMA_OK = any(m["name"] == t.MODEL for m in json.loads(r.read())["models"])
    except Exception:
        OLLAMA_OK = False
    return OLLAMA_OK


def ping(cfg: dict):
    """Báo máy chủ là máy vẫn sống (khi chưa nhận việc được). Lỗi thì bỏ qua."""
    try:
        api(cfg, "POST", "/ping", {}, timeout=15)
    except Exception:
        pass


_PROGRESS_ON = True  # máy chủ cũ chưa có /progress (404): thôi không gửi nữa


def job_total(job: dict) -> int:
    """Tổng số ký tự chữ của một việc, để tính phần trăm tiến độ (cùng cách đếm với translator.Progress)."""
    d, n = job.get("data") or {}, t.plain_len
    if job["type"] == "post":
        return sum(n(d.get(k) or "") for k in ("title", "excerpt", "content", "seo_title", "seo_desc")) + \
            sum(n(v or "") for v in (d.get("image_alts") or {}).values())
    if job["type"] == "term":
        return sum(n(d.get(k) or "") for k in ("name", "description", "seo_title", "seo_desc"))
    if job["type"] in ("newsbody", "newsref"):
        return sum(n(p or "") for p in d.get("paras") or []) + n(d.get("title") or "")
    if job["type"] == "review":
        return sum(n(p.get("src") or "") for p in d.get("pairs") or [])
    if job["type"] == "verify":
        return sum(n(p.get("src") or "") for p in d.get("items") or [])
    if job["type"] == "data" and d.get("format") == "items":
        return sum(n(x or "") for x in d.get("items") or [])
    return n(d.get("text") or "")


def send_progress(cfg: dict, ids: list, t0: float):
    global _PROGRESS_ON
    if not _PROGRESS_ON:
        return
    try:
        api(cfg, "POST", "/progress", {"ids": ids, "elapsed": round(time.time() - t0), **t.PROGRESS.snapshot()}, timeout=15)
    except urllib.error.HTTPError as e:
        if e.code == 404:
            _PROGRESS_ON = False
    except Exception:  # noqa: BLE001 — mạng chập chờn: lần sau gửi lại
        pass


@contextmanager
def keepalive(cfg: dict, ids: list):
    """Trong lúc dịch: luồng phụ báo tiến độ mỗi PROGRESS_EVERY giây (/progress) và gia hạn việc mỗi
    EXTEND_EVERY giây (/extend, bài dài có thể quá 30 phút) để máy chủ không trả việc về hàng đợi."""
    stop = threading.Event()
    t0 = time.time()

    def loop():
        last_extend = time.time()
        while not stop.wait(PROGRESS_EVERY):
            send_progress(cfg, ids, t0)
            if time.time() - last_extend < EXTEND_EVERY:
                continue
            last_extend = time.time()
            for i in ids:
                try:
                    api(cfg, "POST", "/extend", {"id": i}, timeout=30)
                except Exception as e:  # noqa: BLE001 — máy chủ cũ chưa có /extend, mạng chập chờn: bỏ qua
                    log.warning("không gia hạn được #%s: %s", i, e)

    th = threading.Thread(target=loop, daemon=True)
    th.start()
    CURRENT[:] = [cfg, list(ids)]
    try:
        yield
    finally:
        stop.set()
        CURRENT[:] = []


# Việc đang làm [cfg, [id…]]: bị tắt giữa chừng (launchctl kickstart, tắt máy) thì trả ngay về hàng đợi,
# không để máy chủ chờ hết CLAIM_TTL 30 phút mới giao lại
CURRENT: list = []


def _release_on_exit(signum, frame):
    if CURRENT:
        cfg, ids = CURRENT[0], CURRENT[1]
        for i in ids:
            try:
                api(cfg, "POST", "/fail", {"id": i, "error": "worker khởi động lại giữa chừng, trả việc về hàng đợi"}, timeout=5)
            except Exception:  # noqa: BLE001
                pass
        log.info("dừng giữa chừng: đã trả %d việc về hàng đợi", len(ids))
    os._exit(0)


# Lỗi do máy / tài khoản, không do bài: không được làm hỏng việc (từng làm hỏng 8.085 việc trong 4 giờ khi token API bị thu hồi)
MACHINE_FAULT_RE = re.compile(
    r"oauth|invalid_grant|revoked|authentication_error|permission_error|invalid x-api-key|api key|(?:Error code|HTTP)[: ]+40[13]\b"
    r"|credit balance|billing|chưa có API key", re.I)
PAUSE_UNTIL = [0.0]


def machine_fault(e) -> bool:
    return type(e).__name__ in ("AuthenticationError", "PermissionDeniedError") or bool(MACHINE_FAULT_RE.search(str(e)))


def release_jobs(cfg: dict, ids: list, err: str):
    """Trả việc về hàng đợi không tính lượt thử (máy chủ cũ không hiểu release: việc vẫn về hàng đợi, chỉ mất một lượt)."""
    for i in ids:
        try:
            api(cfg, "POST", "/fail", {"id": i, "error": ("lỗi của máy, trả việc: " + err)[:1500], "release": 1}, timeout=15)
        except Exception:  # noqa: BLE001 — việc tự quay lại hàng đợi sau CLAIM_TTL
            pass
    PAUSE_UNTIL[0] = time.time() + MACHINE_PAUSE
    log.error("lỗi của máy (%s): trả %d việc về hàng đợi, nghỉ %d giây", err[:200], len(ids), MACHINE_PAUSE)


# Số lần mỗi việc đã hỏng trên máy này (id việc -> số lần): lượt sau đổi seed / nhiệt độ (translator.RETRY_ROUND),
# không thì máy chủ giao lại việc và model trả y bản dịch sai cũ. Mất khi worker khởi động lại: không sao.
FAILS: dict = {}


# ---------------------------------------------------------------- Lỗi đã học (bảng dùng chung trên máy chủ, 19/12)
FIXES_EVERY = 1800  # giây giữa hai lần tải bảng quy tắc


def refresh_fixes(cfg: dict) -> None:
    """Tải bảng "Lỗi đã học" (GET /fixes) vào translator: lỗi cũ tự sửa trước khi kiểm tra, không cần AI."""
    try:
        t.set_fixes(api(cfg, "GET", "/fixes", timeout=30).get("fixes") or [])
    except Exception as e:  # noqa: BLE001 - máy chủ chưa có bảng / mất mạng: dùng quy tắc đang có
        log.warning("không tải được bảng lỗi đã học: %s", e)


def flush_fixes(cfg: dict, job_id=0) -> None:
    """Gửi quy tắc mới học và số lần đã tự sửa lên máy chủ."""
    if t.NEW_FIXES:
        items = [dict(x, job=job_id) for x in t.NEW_FIXES]
        try:
            api(cfg, "POST", "/fixes", {"items": items}, timeout=30)
            log.info("học %d quy tắc sửa lỗi mới: %s", len(items), "; ".join(f"{x['lang']} «{x['bad']}» → «{x['good']}»" for x in items)[:300])
            t.NEW_FIXES.clear()
        except Exception as e:  # noqa: BLE001 - giữ lại, gửi lần sau
            log.warning("chưa gửi được quy tắc mới: %s", e)
    if t.HITS:
        items = [{"lang": l, "bad": b, "n": n} for (l, b), n in t.HITS.items()]
        try:
            api(cfg, "POST", "/fixes-hits", {"items": items}, timeout=30)
            t.HITS.clear()
        except Exception:  # noqa: BLE001
            pass


def send_failsegs(cfg: dict, job_id) -> None:
    """Máy local: gửi bản sai của các đoạn dịch hỏng để máy Haiku làm lại rồi học quy tắc."""
    if not t.FAILED_OUT:
        return
    try:
        api(cfg, "POST", "/failsegs", {"job": job_id, "items": t.FAILED_OUT[-30:]}, timeout=30)
    except Exception:  # noqa: BLE001
        pass
    t.FAILED_OUT.clear()


def load_failsegs(cfg: dict, job: dict) -> None:
    """Máy Haiku: bản sai máy local đã gửi cho việc này (để học quy tắc khi dịch đúng)."""
    t.FAILSEGS.clear()
    if cfg.get("engine") != "claude":
        return
    try:
        for x in api(cfg, "GET", f"/failsegs?job={int(job['id'])}", timeout=30).get("segs") or []:
            if x.get("lang") == job.get("lang") and x.get("src"):
                t.FAILSEGS[x["src"]] = {"out": x.get("out") or "", "error": x.get("error") or ""}
    except Exception:  # noqa: BLE001
        pass


def report_fail(cfg: dict, job_id, err: str):
    """Báo lỗi phía worker về máy chủ (lỗi thì bỏ qua: việc tự quay lại hàng đợi sau CLAIM_TTL)."""
    try:
        api(cfg, "POST", "/fail", {"id": job_id, "error": err[:1500]})
    except Exception:
        pass


def do_job(job: dict) -> dict:
    """Làm một việc. Việc dịch lại sau khi kiểm tra thấy lỗi có data.feedback: đưa vào lời dặn model."""
    t.FEEDBACK = [str(x) for x in (job.get("data") or {}).get("feedback") or []][:8]
    t.POST_TERMS, t.POST_TERMS_LANG = {}, ""  # từ khoá chính của bài trước (translate_post đặt) không áp sang việc này
    t.STRICT_EN = job.get("type") in ("post", "term")
    try:
        return _do_job(job)
    finally:
        t.FEEDBACK = []
        t.STRICT_EN = False


def _do_job(job: dict) -> dict:
    lang, d = job["lang"], job["data"]
    if job["type"] == "review":  # kiểm tra bản dịch của máy khác: trả danh sách lỗi
        return {"errors": t.review_pairs(d.get("pairs") or [], lang, d.get("from") or "vi", d.get("hints") or []),
                "checked": len(d.get("pairs") or [])}
    if job["type"] == "verify":  # AI thẩm định từng lời chê của máy kiểm tra (review.php complete_verify)
        return {"verdicts": t.verify_issues(d.get("items") or [], lang, d.get("from") or "vi")}
    if job["type"] == "post":
        if getattr(t, "LEAN", False):
            import lean  # noqa: PLC0415
            r = lean.translate_post_lean(d, lang)
        else:
            r = t.translate_post(d, lang)
        out = {k: r[k] for k in ("title", "content", "excerpt", "seo_title", "seo_desc")}
        if r.get("focus_kw"):
            out["focus_kw"] = r["focus_kw"]  # từ khoá chính Rank Math theo ngôn ngữ đích (máy chủ chỉ lưu khi có trong tiêu đề)
        out["slug"] = t.make_slug(r["title"], lang)  # mọi ngôn ngữ: slug ngắn bằng chữ của ngôn ngữ đó
        return out
    if job["type"] == "term":
        # Chữ viết tắt / mã in hoa (LAB, BP, CASH, REQ…): giữ nguyên, không gửi model (model hay bịa hoặc dịch nghĩa)
        src = d.get("from") or "vi"
        name = d["name"] if re.fullmatch(r"[A-Z0-9][A-Z0-9.&+\-]{1,9}", d["name"].strip()) and re.search(r"[A-Z]", d["name"]) \
            else t.translate_text(d["name"], lang, "category name (1-4 words)", src=src)
        out = {"name": name, "description": t.translate_html(d.get("description") or "", lang, "category description", src=src)}
        for k, kind in (("seo_title", "SEO title"), ("seo_desc", "SEO meta description")):
            if d.get(k):
                p, saved = t.protect(d[k])
                out[k] = t.restore(t.translate_text(p, lang, kind, src=src), saved)
        if lang == "en":
            out["slug"] = t.slugify(name)
        return out
    if job["type"] == "string":
        kind = "website menu label (1-4 words)" if d.get("context") == "menu" else "website UI text"
        # Khoá biến %s, {ten} thành thẻ như run_strings (17/12: đường này không khoá, model viết lệch biến,
        # máy chủ trả 422 "thiếu/thừa biến" và việc lặp lại mãi)
        return {"text": _translate_ui(d["text"], lang, kind)}
    if job["type"] == "news":  # tiêu đề tin (plugin Theo dõi tin): tiếng Anh/Trung… -> tiếng Việt
        p, saved = t.protect(d["text"])
        return {"text": t.restore(t.translate_text(p, lang, "news headline", src=d.get("from", "auto")), saved)}
    if job["type"] in ("newsbody", "newsref"):  # nội dung tin / bản tham khảo trong bản nháp: giữ đúng số đoạn
        src = d.get("from", "auto")
        out = {"paras": t.translate_paragraphs(d.get("paras") or [], lang, src)}
        if d.get("title"):
            p, saved = t.protect(d["title"])
            out["title"] = t.restore(t.translate_text(p, lang, "news headline", src=src), saved)
        return out
    if job["type"] == "data":  # dữ liệu coin/sàn: trường tự viết (vi) hoặc mô tả CoinGecko (en)
        src = d.get("from", "vi")
        if d.get("format") == "items":
            out = []
            for it in d.get("items", []):
                p, saved = t.protect(it)
                out.append(t.restore(t.translate_text(p, lang, "short field of a crypto data page", src=src), saved))
            return {"items": out}
        return {"text": t.translate_html(d.get("text", ""), lang, "description on a crypto data page", src=src)}
    raise ValueError(f"loại việc lạ: {job['type']}")


_VAR_RE = re.compile(r"%(?:\d+\$)?[sd]|\{[a-z_]+\}")


def _lock_vars(text: str, saved: dict) -> str:
    """Biến %s, %1$s, {ten} -> thẻ giữ chỗ <x9NN/> (model giữ thẻ tốt hơn giữ biến; kiểm tra thẻ bắt thiếu/thừa)."""
    n = [900]
    def sub(m):
        n[0] += 1
        k = f"<x{n[0]}/>"
        saved[k] = m.group(0)
        return k
    return _VAR_RE.sub(sub, text)


def _vars(s: str) -> list:
    return sorted(re.findall(r"%(?:\d+\$)?[sd]|\{[a-z_]+\}", s or ""))


# Số tạm thay cho biến khi model cứ làm rơi thẻ giữ chỗ: 3 chữ số (không có dấu phân cách hàng nghìn ở mọi ngôn ngữ)
_VAR_NUMS = ("947", "863", "718", "592", "439", "376")


def _translate_ui(text: str, lang: str, kind: str) -> str:
    """Dịch chuỗi giao diện có biến %s, {ten}: khoá biến thành thẻ giữ chỗ. Model vẫn làm rơi thẻ (ja hay bỏ <x1/>, 18/12)
    thì dịch lại với biến thay bằng số tạm (model giữ số tốt hơn giữ thẻ), mỗi số phải xuất hiện đúng một lần rồi đổi lại."""
    p, saved = t.protect(text)
    p = _lock_vars(p, saved)
    try:
        r = t.restore(t.translate_text(p, lang, kind), saved)
    except t.TranslateError as e:
        keys = [k for k, v in saved.items() if _VAR_RE.fullmatch(v) and k in p]
        nums = [n for n in _VAR_NUMS if n not in text][: len(keys)]
        if "thẻ lệch" not in str(e) or not keys or len(nums) < len(keys):
            raise
        q = p
        for k, n in zip(keys, nums):
            q = q.replace(k, n)
        out = t.translate_text(q, lang, kind)
        for k, n in zip(keys, nums):
            if len(re.findall(r"(?<!\d)%s(?!\d)" % n, out)) != 1:
                raise
            out = re.sub(r"(?<!\d)%s(?!\d)" % n, lambda m, k=k: k, out)
        r = t.restore(out, saved)
    if _vars(r) != _vars(text):
        raise ValueError("bản dịch vẫn thiếu/thừa biến sau khi khoá biến")
    return r


def run_strings(cfg: dict, batch: int = 25, jobs: list | None = None) -> int:
    """Dịch chuỗi giao diện theo lô. Trả số việc đã làm (cả việc lỗi).
    jobs: việc đã nhận sẵn; không có thì tự nhận tối đa batch*2 chuỗi (máy chủ giới hạn 50 việc một lần)."""
    if jobs is None:
        jobs = api(cfg, "POST", "/claim", {"limit": batch * 2, "types": ["string"]}).get("jobs", [])
    jobs = [j for j in jobs if j.get("type") == "string"]
    total = len(jobs)
    t.FEEDBACK = []
    # Chuỗi dịch lại theo góp ý: dịch riêng từng chuỗi qua do_job để đưa góp ý vào lời dặn model
    for j in [j for j in jobs if (j.get("data") or {}).get("feedback")]:
        jobs.remove(j)
        try:
            t.PROGRESS.start(job_total(j))
            with keepalive(cfg, [j["id"]]):
                data = do_job(j)
            api(cfg, "POST", "/result", {"id": j["id"], "hash": j.get("hash", ""), "data": data}, timeout=120)
            log.info("xong #%s string→%s (dịch lại theo góp ý): %s", j["id"], j["lang"], str(data.get("text", ""))[:80])
        except urllib.error.HTTPError as e:
            log.error("lỗi #%s string→%s: máy chủ trả HTTP %s %s", j["id"], j["lang"], e.code, http_reason(e))
        except Exception as e:  # noqa: BLE001
            if machine_fault(e):
                t.FEEDBACK = []
                release_jobs(cfg, [j["id"]] + [x["id"] for x in jobs if (x.get("data") or {}).get("feedback")]
                             + [x["id"] for x in jobs if not (x.get("data") or {}).get("feedback")], str(e))
                return total
            log.error("lỗi #%s string→%s: %s", j["id"], j["lang"], e)
            report_fail(cfg, j["id"], str(e))
        t.FEEDBACK = []
    if not jobs:
        return total
    by_lang: dict[str, list] = {}
    for j in jobs:
        by_lang.setdefault(j["lang"], []).append(j)
    t.PROGRESS.start(sum(t.plain_len(j["data"]["text"]) for j in jobs))
    with keepalive(cfg, [j["id"] for j in jobs]):
        for lang, js in by_lang.items():
            for i in range(0, len(js), batch):
                part = js[i:i + batch]
                t.PROGRESS.part = f"lô chuỗi →{lang} {i // batch + 1}/{-(-len(js) // batch)}"
                t0 = time.time()
                try:
                    res = t.translate_batch([j["data"]["text"] for j in part], lang)
                except Exception as e:  # noqa: BLE001 — cả lô hỏng: báo lỗi từng việc, sang lô sau
                    if machine_fault(e):  # trả lô này và mọi lô chưa làm
                        left = [j["id"] for j in part]
                        seen = False
                        for l2, js2 in by_lang.items():
                            seen = seen or l2 == lang
                            if seen:
                                left += [j["id"] for j in (js2[i + batch:] if l2 == lang else js2)]
                        release_jobs(cfg, left, str(e))
                        return total
                    log.error("lỗi lô chuỗi →%s: %s", lang, e)
                    for j in part:
                        report_fail(cfg, j["id"], str(e))
                    continue
                items = []
                for j, r in zip(part, res):
                    try:
                        if r is not None and _vars(r) != _vars(j["data"]["text"]):
                            r = None  # mất/thừa biến %s, {ten} -> dịch riêng (có kiểm tra thẻ)
                        if r is None:  # dịch riêng mục lỗi: khoá thẻ HTML và biến thành thẻ giữ chỗ, dịch xong gắn lại
                            r = _translate_ui(j["data"]["text"], lang, "website UI text")
                        items.append({"id": j["id"], "hash": j.get("hash", ""), "data": {"text": r}})
                    except Exception as e:  # noqa: BLE001
                        if machine_fault(e):
                            release_jobs(cfg, [j["id"]], str(e))
                            continue
                        log.error("lỗi chuỗi #%s→%s: %s", j["id"], lang, e)
                        report_fail(cfg, j["id"], str(e)[:500])
                ok = 0
                if items:
                    try:
                        ok = api(cfg, "POST", "/results", {"items": items}, timeout=120).get("ok", 0)
                    except urllib.error.HTTPError as e:
                        # Máy chủ đã nhận và tự báo lỗi từng việc: không gọi /fail nữa
                        log.error("gửi lô chuỗi →%s lỗi HTTP %s", lang, e.code)
                    except Exception as e:  # noqa: BLE001 — không tới được máy chủ
                        log.error("không gửi được lô chuỗi →%s: %s", lang, e)
                        for it in items:
                            report_fail(cfg, it["id"], f"không gửi được kết quả: {e}")
                log.info("lô chuỗi →%s: %d/%d trong %.0fs", lang, ok, len(part), time.time() - t0)
    return total


def run(once: bool = False, only: list | None = None, max_jobs: int = 0):
    cfg = load_config()
    once = once or bool(only) or bool(max_jobs)  # chạy giới hạn từ dòng lệnh: hết việc thì dừng
    only = only or cfg["only"]                    # loại việc theo máy (worker.json) khi không chỉ định
    log.info("worker %s bắt đầu, model %s, ctx %d, nhận %s, server %s", VERSION, t.MODEL, t.NUM_CTX, ",".join(only) or "mọi loại", cfg["url"])
    done = 0
    skips = 0  # số lần liên tiếp máy chủ chỉ trả việc "skip"
    idle = 0   # số lần liên tiếp không có việc (chờ lâu dần, đỡ tải máy chủ khi hàng đợi trống)
    names_check = 0.0
    seen_sent = time.time()
    fixes_check = 0.0
    while True:
        if time.time() - fixes_check > FIXES_EVERY:
            fixes_check = time.time()
            refresh_fixes(cfg)
        if time.time() - names_check > 3600:  # mỗi giờ xem names.json / local_names.json đã cũ chưa
            names_check = time.time()
            refresh_names(cfg)
            refresh_local(cfg)
        if time.time() - seen_sent > SEEN_EVERY:
            seen_sent = time.time()
            send_seen(cfg)
        reload_names()  # file vừa được ghi (bởi tiến trình này hoặc tiến trình khác): nạp lại danh sách tên
        if max_jobs and done >= max_jobs:  # kiểm trước khi nhận việc: không bỏ rơi việc đã nhận
            log.info("đủ %d việc, dừng", max_jobs)
            return
        if PAUSE_UNTIL[0] > time.time():
            if once:
                return
            time.sleep(min(30, PAUSE_UNTIL[0] - time.time()))
            continue
        if not ollama_ready():
            log.warning("Ollama chưa chạy hoặc chưa có model %s", t.MODEL)
            ping(cfg)
            if once:
                return
            time.sleep(ERROR_SLEEP)
            continue
        try:
            body = {"limit": 1}
            if only:
                body["types"] = only
            jobs = api(cfg, "POST", "/claim", body).get("jobs", [])
        except Exception as e:  # noqa: BLE001 — mạng, HTTP, JSON hỏng…: chờ rồi thử lại
            log.warning("không lấy được việc: %s", e)
            if once:
                return
            time.sleep(ERROR_SLEEP)
            continue
        had_skip = any(j.get("type") == "skip" for j in jobs)
        jobs = [j for j in jobs if j.get("type") != "skip"]
        if not jobs:
            if had_skip and skips < SKIP_MAX:  # việc phải chờ chắn đầu hàng đợi: hỏi lại ngay để lấy việc sau nó
                skips += 1
                continue
            skips = 0
            if once:
                log.info("hết việc")
                return
            idle += 1
            wait = min(IDLE_MAX, IDLE_SLEEP * 2 ** min(idle - 1, 4))
            time.sleep(wait * random.uniform(0.7, 1.0))  # lệch nhau để các tiến trình không hỏi cùng lúc
            continue
        skips = 0
        idle = 0
        # Chuỗi giao diện dịch chỉ khoảng 1 giây: nhận thêm cả lô chuỗi rồi dịch chung với việc vừa nhận,
        # khỏi tốn một vòng /claim + /result cho từng chuỗi (GPU phải chờ mạng gần nửa thời gian)
        if len(jobs) == 1 and jobs[0].get("type") == "string" and (not only or "string" in only):
            more = []
            try:
                more = api(cfg, "POST", "/claim", {"limit": 49, "types": ["string"]}).get("jobs", [])
            except Exception as e:  # noqa: BLE001 — không nhận thêm được: làm riêng việc đã có
                log.warning("không nhận thêm được lô chuỗi: %s", e)
            try:
                done += max(1, run_strings(cfg, jobs=jobs + more))
            except Exception as e:  # noqa: BLE001 — lỗi ngoài dự kiến: việc tự quay lại hàng đợi sau CLAIM_TTL
                log.error("lỗi lô chuỗi: %s", e)
                done += 1
            continue
        for job in jobs:
            done += 1
            t0 = time.time()
            what = f"#{job['id']} {job['type']}→{job['lang']}"
            try:
                t.PROGRESS.start(job_total(job))
                t.RETRY_ROUND = min(FAILS.get(job["id"], 0), 3)
                t.FAILED_OUT.clear()
                load_failsegs(cfg, job)
                with keepalive(cfg, [job["id"]]):
                    data = do_job(job)
            except Exception as e:  # noqa: BLE001 — dịch hỏng: báo về server để thử lại sau
                if machine_fault(e):
                    release_jobs(cfg, [j["id"] for j in jobs[jobs.index(job):]], str(e))
                    break
                if len(FAILS) > 5000:
                    FAILS.clear()
                FAILS[job["id"]] = FAILS.get(job["id"], 0) + 1
                log.error("lỗi %s: %s", what, e)
                if cfg.get("engine") != "claude":
                    send_failsegs(cfg, job["id"])
                flush_fixes(cfg, job["id"])
                report_fail(cfg, job["id"], str(e))
                continue
            try:
                api(cfg, "POST", "/result", {"id": job["id"], "hash": job.get("hash", ""), "data": data}, timeout=120)
                title = data.get("title") or data.get("name") or job.get("data", {}).get("okey") or data.get("text") or ""
                if job["type"] == "review":
                    title = f"{len(data['errors'])} lỗi / {data['checked']} đoạn"
                elif job.get("data", {}).get("feedback"):
                    title = f"[dịch lại theo góp ý] {title}"
                flush_fixes(cfg, job["id"])
                reuse = f" (dùng lại {t.PROGRESS.cached} đoạn đã dịch)" if t.PROGRESS.cached else ""
                log.info("xong %s trong %.0fs%s: %s", what, time.time() - t0, reuse, str(title)[:80])
            except urllib.error.HTTPError as e:
                # Máy chủ nhận nhưng lưu lỗi: nó đã tự đánh lỗi việc với lý do thật, không gọi /fail nữa
                why = http_reason(e)
                if e.code == 422:  # kiểm tra tự động trên máy chủ trả bản dịch về dịch lại (không phải lỗi máy chủ)
                    FAILS[job["id"]] = FAILS.get(job["id"], 0) + 1
                    log.warning("trả lại %s: %s", what, why)
                else:
                    log.error("lỗi %s: máy chủ trả HTTP %s %s", what, e.code, why)
            except Exception as e:  # noqa: BLE001 — không tới được máy chủ: báo lỗi (máy chủ bỏ qua nếu việc đã xong)
                log.error("lỗi %s: không gửi được kết quả: %s", what, e)
                report_fail(cfg, job["id"], f"không gửi được kết quả: {e}")


if __name__ == "__main__":
    import signal
    signal.signal(signal.SIGTERM, _release_on_exit)
    signal.signal(signal.SIGINT, _release_on_exit)
    if load_config().get("engine") == "claude":  # máy dịch Claude API: nhiều tiến trình song song (claude_engine.py)
        import claude_engine
        claude_engine.main(load_config())
    elif "--strings" in sys.argv:  # chỉ dịch chuỗi giao diện, theo lô, đến khi hết
        c = load_config()
        while run_strings(c):
            pass
        log.info("hết chuỗi cần dịch")
    else:
        # --only=data,string : chỉ nhận các loại việc này; --max=N : dừng sau N việc
        opt = dict(a[2:].split("=", 1) for a in sys.argv[1:] if a.startswith("--") and "=" in a)
        run(once="--once" in sys.argv, only=opt["only"].split(",") if "only" in opt else None, max_jobs=int(opt.get("max", 0)))
