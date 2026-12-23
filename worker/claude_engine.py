"""Máy dịch Claude (API) cho worker DeftBlock.

Cùng hàng đợi, cùng quy trình dịch với worker Qwen (bảo vệ thẻ, kiểm tra thẻ, sót tiếng Việt, độ dài…); chỉ thay chỗ gọi
model (translator._chat) bằng Claude API. Chạy N tiến trình con song song, mỗi con là một vòng lặp worker bình thường
(run() trong worker.py), nên các biến dùng chung của translator (góp ý dịch lại, tiến độ) không đụng nhau.

worker-claude.json (đặt qua biến môi trường DB_WORKER_CONFIG):
  {"url": "https://example.com", "token": "...", "engine": "claude", "model": "claude-haiku-5-5",
   "processes": 12, "effort": "low", "caps": ["feedback"]}
Đăng nhập API: CHỈ dùng API key, trong file ~/.config/deftblock/anthropic.key (đổi đường dẫn bằng "api_key_file") hoặc biến
ANTHROPIC_API_KEY. Không dùng OAuth của `ant auth login`: N tiến trình cùng làm mới một refresh token thì phía Anthropic
thu hồi cả phiên (12/2026: mất đăng nhập, hỏng 8.085 việc).
"""
from __future__ import annotations

import logging
import multiprocessing as mp
import os
import time

log = logging.getLogger(__name__)

_client = None
_effort = "low"


KEY_FILE = os.path.expanduser("~/.config/deftblock/anthropic.key")


def api_key(cfg: dict | None = None) -> str:
    """API key từ file (một dòng) hoặc ANTHROPIC_API_KEY; rỗng nếu chưa có."""
    path = os.path.expanduser((cfg or {}).get("api_key_file") or KEY_FILE)
    try:
        with open(path, encoding="utf-8") as f:
            k = f.read().strip()
        if k:
            return k
    except OSError:
        pass
    return os.environ.get("ANTHROPIC_API_KEY", "").strip()


_cfg: dict = {}
# Token đã dùng trong tiến trình này (cộng dồn); _child ghi vào log số token và tiền của từng việc
USAGE = {"in": 0, "cache_read": 0, "cache_write": 0, "out": 0, "calls": 0}
# Giá USD / 1 triệu token (Claude Haiku 5.5, prompt tới 100K token); đổi bằng "price_in" / "price_out" trong worker-claude.json.
# Đọc cache tính 10% giá đầu vào, ghi cache 125%.
PRICE_IN, PRICE_OUT = 0.10, 0.50


def cost(u: dict) -> float:
    return (u["in"] * PRICE_IN + u["cache_read"] * PRICE_IN * 0.1 + u["cache_write"] * PRICE_IN * 1.25 + u["out"] * PRICE_OUT) / 1e6


def _get_client():
    global _client
    if _client is None:
        import anthropic
        os.environ.pop("ANTHROPIC_BASE_URL", None)  # luôn gọi API Anthropic thật
        key = api_key(_cfg)
        if not key:  # không bao giờ rơi về OAuth (hồ sơ ~/.config/anthropic)
            raise RuntimeError("chưa có API key (" + KEY_FILE + ")")
        _client = anthropic.Anthropic(api_key=key, max_retries=4)
    return _client


def claude_chat(messages, temperature=0.2, timeout=600, fmt=None, max_out=None, seed=None, model=None):
    """Thay translator._chat (Ollama). messages kiểu Ollama: phần tử role=system đầu tiên là lời dặn.
    temperature/seed/fmt bỏ qua (Claude Haiku 5.5 không nhận tham số lấy mẫu khác mặc định)."""
    import translator as t
    system = "\n\n".join(m["content"] for m in messages if m["role"] == "system")
    conv = [{"role": m["role"], "content": m["content"]} for m in messages if m["role"] != "system"]
    if fmt:  # yêu cầu JSON (lô chuỗi, kiểm tra bản dịch): nhắc trong lời dặn
        system += "\n\nReply with valid JSON only, no other text."
    max_tokens = max_out or max(1024, int(len(conv[-1]["content"]) * 3) + 512)
    t.PROGRESS.chat_t0 = time.time()
    try:
        resp = _get_client().with_options(timeout=timeout).messages.create(
            model=model or t.MODEL,
            max_tokens=max_tokens,
            system=[{"type": "text", "text": system, "cache_control": {"type": "ephemeral"}}],
            messages=conv,
            output_config={"effort": _effort},
        )
    finally:
        t.PROGRESS.chat_t0 = None
    t.PROGRESS.calls += 1
    t.PROGRESS.tokens += int(resp.usage.output_tokens or 0)
    u = resp.usage
    USAGE["in"] += int(u.input_tokens or 0)
    USAGE["cache_read"] += int(getattr(u, "cache_read_input_tokens", 0) or 0)
    USAGE["cache_write"] += int(getattr(u, "cache_creation_input_tokens", 0) or 0)
    USAGE["out"] += int(u.output_tokens or 0)
    USAGE["calls"] += 1
    if resp.stop_reason == "refusal":
        cat = getattr(resp.stop_details, "category", None) if resp.stop_details else None
        raise t.TranslateError(f"Claude từ chối ({cat or 'không rõ'})")
    out = "".join(b.text for b in resp.content if b.type == "text").strip()
    if resp.stop_reason == "max_tokens":
        log.warning("Claude dừng vì max_tokens (%d)", max_tokens)
    return out


FIX_MODEL = "claude-haiku-5-5"


def fix_chat(messages, temperature=0.0, timeout=300, fmt=None, max_out=None, seed=None):
    """Cho máy Qwen: Claude sửa riêng một đoạn Qwen dịch hỏng (translator.FIX_CHAT). Ghi token / tiền vào log."""
    before = dict(USAGE)
    try:
        return claude_chat(messages, temperature, timeout, fmt, max_out, seed, model=FIX_MODEL)
    finally:
        d = {k: USAGE[k] - before[k] for k in USAGE}
        log.info("Claude sửa đoạn: vào %d (+cache %d), ra %d token = $%.5f", d["in"], d["cache_read"], d["out"], cost(d))


def _child(n: int):
    """Một tiến trình con: vòng lặp worker bình thường với model Claude."""
    import worker as w  # noqa: PLC0415 — nạp trong tiến trình con (spawn)
    import translator as t
    global _effort, _cfg, PRICE_IN, PRICE_OUT
    cfg = w.load_config()
    _cfg = cfg
    _effort = cfg.get("effort", "low")
    PRICE_IN = float(cfg.get("price_in", PRICE_IN))
    PRICE_OUT = float(cfg.get("price_out", PRICE_OUT))
    _orig_do_job = w.do_job

    def do_job_logged(job):
        """Ghi số lần gọi, token và tiền của từng việc (đo chi phí thật của máy Claude)."""
        before = dict(USAGE)
        try:
            return _orig_do_job(job)
        finally:
            d = {k: USAGE[k] - before[k] for k in USAGE}
            w.log.info("chi phí #%s %s→%s: %d lần gọi, vào %d (+cache đọc %d, ghi %d), ra %d token = $%.5f",
                       job.get("id"), job.get("type"), job.get("lang"), d["calls"], d["in"], d["cache_read"], d["cache_write"],
                       d["out"], cost(d))
    w.do_job = do_job_logged
    t._chat = claude_chat
    w.ollama_ready = lambda: True  # không cần Ollama
    logging.getLogger("httpx").setLevel(logging.WARNING)  # không ghi mỗi lần gọi API vào log
    import signal
    signal.signal(signal.SIGTERM, w._release_on_exit)  # bị dừng giữa chừng: trả việc đang làm về hàng đợi ngay
    signal.signal(signal.SIGINT, w._release_on_exit)
    w.log.info("Claude #%d bắt đầu (model %s, effort %s)", n, t.MODEL, _effort)
    w.run()


def main(cfg: dict):
    """Tiến trình mẹ: giữ đủ N tiến trình con, con nào chết thì chạy lại."""
    n = max(1, min(64, int(cfg.get("processes", 8))))
    ctx = mp.get_context("spawn")
    procs: dict[int, mp.Process] = {}

    def stop(signum, frame):  # launchd dừng máy Claude: dừng các tiến trình con (mỗi con tự trả việc về hàng đợi)
        for p in procs.values():
            if p.is_alive():
                p.terminate()
        for p in procs.values():
            p.join(10)
        os._exit(0)

    import signal
    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGINT, stop)
    if not api_key(cfg):  # chưa có key: không chạy tiến trình con (chúng chỉ nhận việc rồi trả lại)
        log.error("máy Claude: chưa có API key, tạo file %s (một dòng) rồi máy tự chạy", cfg.get("api_key_file") or KEY_FILE)
        while not api_key(cfg):
            time.sleep(60)
    log.info("máy Claude: %d tiến trình song song, model %s", n, cfg.get("model"))
    while True:
        for i in range(n):
            p = procs.get(i)
            if p is None or not p.is_alive():
                if p is not None:
                    log.warning("tiến trình Claude #%d dừng (mã %s), chạy lại", i, p.exitcode)
                p = ctx.Process(target=_child, args=(i,), daemon=False)
                p.start()
                procs[i] = p
                time.sleep(0.5)
        time.sleep(15)
