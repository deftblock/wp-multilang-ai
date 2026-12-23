"""Dịch gọn một bài viết: cả bài trong MỘT lần gọi model (máy Claude API), thay cho mỗi đoạn một lần gọi.

Vì sao: quy trình thường (translator.translate_post) gọi model riêng cho từng đoạn, tiêu đề, mô tả, SEO, alt ảnh, mỗi lần kèm
cả bộ lời dặn (~1.500-2.000 token) và thêm một lần "biên tập lại" (POLISH): ~20-30 lần gọi mỗi bài mỗi ngôn ngữ. Với API trả
theo token, bộ lời dặn lặp lại chiếm phần lớn chi phí. Ở đây: gom mọi phần chưa có trong bộ nhớ đệm thành một mảng JSON, gọi
một lần, rồi kiểm tra TỪNG phần bằng đúng các luật của quy trình thường (thẻ, tên/ngày bắt buộc, sót tiếng Việt, lẫn chữ
viết, thêm/bớt nội dung, số). Phần nào trượt mới dịch lại riêng bằng quy trình thường (translate_text, có sửa lỗi và khoá tên).

Bộ nhớ đệm từng đoạn giữ nguyên: sửa một đoạn của bài thì chỉ đoạn đó được gửi lại.
Bật bằng "lean": true trong worker.json (mặc định bật cho máy Claude, tắt cho máy Qwen).
"""
from __future__ import annotations

import json
import logging
import re

import translator as t

log = logging.getLogger(__name__)

MAX_SRC = 9000  # ký tự nguồn tối đa mỗi lần gọi (bài dài hơn chia nhiều lần, vẫn ít hơn nhiều so với mỗi đoạn một lần)

KIND_NOTE = {
    "headline": "headline of the article",
    "SEO title (max 60 characters)": "SEO title, at most 60 characters",
    "SEO meta description (max 160 characters)": "SEO meta description, at most 160 characters",
    "summary": "summary of the article",
    "article body": "part of the article body",
    "image alt text": "image alt text (short)",
}


def _has_letters(s: str) -> bool:
    return bool(re.search(r"[^\W\d_]", t.TAG_RE.sub("", s)))


def check(src: str, out: str, lang: str, from_: str = "vi") -> str:
    """Các luật kiểm tra của translate_text (verify) cho một phần dịch. Rỗng = đạt, ngược lại là lý do."""
    try:
        t._check_marks(src, out)
    except t.TranslateError as e:
        return str(e)
    miss = [a for a, b in t._musts(src, lang, from_) if not t._must_ok(a, b, out, lang)]
    if miss:
        return "thiếu hoặc viết sai: " + ", ".join(miss[:4])
    plain_in, plain_out = t.TAG_RE.sub("", src).strip(), t.TAG_RE.sub("", out).strip()
    if not plain_out:
        return "bản dịch rỗng"
    if lang != "vi" and t._vi_left(plain_in, plain_out, lang) and (len(out) > 40 or t._norm(plain_out) == t._norm(plain_in)):
        return "còn chữ tiếng Việt"
    why = t._script_issue(plain_in, plain_out, lang, from_) or t._lines_issue(src, out) or (
        t._untranslated_en(plain_in, plain_out, lang) if from_ == "en" else "")
    if why:
        return why
    if len(plain_out) > max(40, (8 if lang == "vi" else 4) * len(plain_in)):
        return "bản dịch dài bất thường"
    why = t._added_text(plain_in, plain_out, lang, from_)
    if why:
        return why
    if lang in t.NUM_CHECK_LANGS:
        gone = t._lost_nums(plain_in, plain_out, lang, from_)
        if gone:
            return "thiếu số " + ", ".join(gone[:4])
    if from_ == "en":
        gone = t._lost_amounts(plain_in, plain_out, lang)
        if gone:
            return "sai số tiền " + ", ".join(gone[:4])
    return ""


def _system(lang: str, items: list[dict], src: str = "vi") -> str:
    sample = " ".join(t.TAG_RE.sub(" ", it["text"]) for it in items)
    s = t._system(lang, "news article (several parts of one post, given as a JSON list)", src, sample)
    musts: list[tuple[str, str]] = []
    for it in items:
        for m in t._musts(it["text"], lang, src):
            if m not in musts:
                musts.append(m)
    if musts:
        diff = [f"{a} → {b}" for a, b in musts if a != b]
        same = [a for a, b in musts if a == b]
        s += ("- Write these exactly as given (dates, times, names): " + "; ".join(diff)
              + ("; keep unchanged: " + ", ".join(same) if same else "") + ".\n")
    s += ("- The input is JSON {\"items\": [{\"id\", \"kind\", \"text\"}, ...]}. Translate every item on its own, keeping its role "
          "(headline, SEO title, body paragraph, image alt...). Reply with JSON {\"translations\": [...]} holding exactly one "
          "string per item, in the same order. Never merge, split, add or drop items.\n"
          "- Copy every tag like <g12>…</g12> and <x34/> exactly once, unchanged; paired tags wrap the matching words.\n"
          "- An item that is a question stays a question.\n")
    return s


def _call(lang: str, items: list[dict], src: str = "vi") -> list[str] | None:
    """Một lần gọi model cho một nhóm phần. None = trả lời hỏng (không phải JSON / sai số phần)."""
    payload = {"items": [{"id": i + 1, "kind": KIND_NOTE.get(it["kind"], it["kind"]), "text": it["text"]} for i, it in enumerate(items)]}
    user = json.dumps(payload, ensure_ascii=False)
    size = sum(len(it["text"]) for it in items)
    raw = t._chat([{"role": "system", "content": _system(lang, items, src)}, {"role": "user", "content": user}],
                  temperature=0.0, fmt="json", max_out=min(32000, int(size * 2.2) + 2048))
    raw = re.sub(r"^```\w*\n?|```\s*$", "", raw.strip()).strip()
    try:
        arr = json.loads(raw).get("translations")
    except (ValueError, AttributeError):
        return None
    if not isinstance(arr, list) or len(arr) != len(items):
        return None
    # Model hay trả mỗi phần dạng {"id", "kind", "text"} thay vì chuỗi: nhận cả hai, xếp theo id nếu có
    if all(isinstance(x, dict) for x in arr):
        if all(isinstance(x.get("id"), int) for x in arr) and sorted(x["id"] for x in arr) == list(range(1, len(arr) + 1)):
            arr = sorted(arr, key=lambda x: x["id"])
        arr = [x.get("text", x.get("translation")) for x in arr]
    if not all(isinstance(x, str) for x in arr):
        return None
    return arr


def translate_items(items: list[dict], lang: str, src: str = "vi") -> None:
    """Điền it["out"] cho mọi phần: bộ nhớ đệm -> gọi gộp -> phần trượt kiểm tra thì dịch lại riêng."""
    todo = []
    for it in items:
        if not _has_letters(it["text"]):
            it["out"] = it["text"]
            t.PROGRESS.tick(it["text"])
            continue
        hit = t._cache_get(it["text"], lang, it["kind"], src)
        if hit is not None:
            it["out"] = hit
            t.PROGRESS.tick(it["text"])
        else:
            todo.append(it)
    groups, cur, n = [], [], 0
    for it in todo:
        if cur and n + len(it["text"]) > MAX_SRC:
            groups.append(cur)
            cur, n = [], 0
        cur.append(it)
        n += len(it["text"])
    if cur:
        groups.append(cur)
    redo = []
    for g in groups:
        arr = _call(lang, g, src)
        if arr is None:  # trả lời hỏng: thử thêm một lần, vẫn hỏng thì dịch riêng từng phần
            arr = _call(lang, g, src)
        if arr is None:
            redo += g
            continue
        for it, out in zip(g, arr):
            out = t._fix_tags(out.strip())
            why = check(it["text"], out, lang, src)
            if why:
                it["why"] = why
                redo.append(it)
            else:
                it["out"] = out
                t._cache_put(it["text"], lang, it["kind"], src, out)
                if t.FAILSEGS and it["text"] in t.FAILSEGS:  # đoạn máy local từng dịch hỏng: học quy tắc
                    t.learn_from_failseg(it["text"], lang, out)
                t.PROGRESS.tick(it["text"])
    for it in redo:  # quy trình thường: báo lỗi cho model sửa, khoá tên, chia đôi đoạn…
        it["out"] = t.translate_text(it["text"], lang, it["kind"], src=src)
    t.PROGRESS.lean_redo = getattr(t.PROGRESS, "lean_redo", 0) + len(redo)
    if redo:
        log.info("dịch gọn →%s: %d/%d phần dịch lại riêng (%s)", lang, len(redo), len(todo),
                 "; ".join(sorted({it.get("why", "trả lời hỏng")[:60] for it in redo}))[:300])


def _segments(protected: str, saved: dict) -> list:
    """Như translator.translate_html: tách theo thẻ giữ chỗ của thẻ khối; trả [chuỗi | dict phần cần dịch]."""
    parts = re.split(r"(<x\d+/>)", protected)
    out, buf = [], ""

    def flush(b):
        m = re.match(r"^((?:\s|<x\d+/>)*)(.*?)((?:\s|<x\d+/>)*)$", b, re.S)
        if m.group(1):
            out.append(m.group(1))
        if m.group(2):
            out.append({"text": m.group(2), "kind": "article body"})
        if m.group(3):
            out.append(m.group(3))

    for part in parts:
        if re.fullmatch(r"<x\d+/>", part) and t.BLOCK_RE.search(saved.get(part, "")) and not t._open_pairs(buf):
            if buf:
                flush(buf)
                buf = ""
            out.append(part)
        else:
            buf += part
    if buf:
        flush(buf)
    return out


def translate_post_lean(post: dict, lang: str) -> dict:
    """Cùng đầu vào / đầu ra với translator.translate_post."""
    import time
    t0 = time.time()
    src = post.get("from") or "vi"
    t.PROGRESS.part = "cả bài (dịch gọn)"
    items: list[dict] = []

    def add(text, kind):
        it = {"text": text, "kind": kind}
        items.append(it)
        return it

    head = {k: add(post[k], kind) for k, kind in (("title", "headline"), ("seo_title", "SEO title (max 60 characters)"),
                                                     ("seo_desc", "SEO meta description (max 160 characters)"))
            if (post.get(k) or "").strip()}
    content = t.translate_shortcode_attrs(post.get("content", ""), lang, src)
    c_prot, c_saved = t.protect(content) if content.strip() else ("", {})
    c_segs = _segments(c_prot, c_saved) if c_prot else []
    for s in c_segs:
        if isinstance(s, dict):
            items.append(s)
    excerpt = post.get("excerpt", "") or ""
    e_prot, e_saved = t.protect(excerpt) if excerpt.strip() else ("", {})
    e_segs = _segments(e_prot, e_saved) if e_prot else []
    for s in e_segs:
        if isinstance(s, dict):
            s["kind"] = "summary"
            items.append(s)
    alts = {}
    for m in t._ALT_RE.finditer(content):  # alt/title ảnh trong nội dung
        v = m.group(2)
        if v.strip() and t.needs_tr(v, src) and v not in alts:
            alts[v] = add(v, "image alt text")
    for v in (post.get("image_alts") or {}).values():
        if v and v.strip() and v not in alts:
            alts[v] = add(v, "image alt text")

    translate_items(items, lang, src)

    def join(segs, saved, src):
        if not segs:
            return src
        txt = "".join(s if isinstance(s, str) else s["out"] for s in segs)
        return t.restore(txt, saved)

    r = {k: t._keep_space(post[k], it["out"]) for k, it in head.items()}
    for k in ("title", "seo_title", "seo_desc"):
        r.setdefault(k, post.get(k) or "")
    out_content = join(c_segs, c_saved, content)
    out_content = t._ALT_RE.sub(lambda m: m.group(1) + (alts[m.group(2)]["out"].replace('"', "&quot;") if m.group(2) in alts else m.group(2)) + m.group(3), out_content)
    r["content"] = out_content
    r["excerpt"] = join(e_segs, e_saved, excerpt)
    r["image_alts"] = {k: alts[v]["out"] for k, v in (post.get("image_alts") or {}).items() if v in alts}
    r["seconds"] = round(time.time() - t0, 1)
    return r
