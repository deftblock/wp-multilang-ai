"""Kiểm thử các hàm thuần của worker/translator.py (không gọi Ollama):  python3 -m unittest discover -s tests/python"""
import os
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "..", "worker"))
import translator as t  # noqa: E402

t._CACHE = False  # không đọc / ghi bộ nhớ đệm thật của worker (lần chạy sau sẽ không gọi model giả nữa)


class ProtectRestore(unittest.TestCase):
    def roundtrip(self, html):
        out, saved = t.protect(html)
        return t.restore(out, saved)

    def test_inline_and_block_tags_survive(self):
        for html in ['<p>Giá <strong>Bitcoin</strong> tăng <a href="/x">mạnh</a></p>',
                     '<h2 id="a">Tiêu đề</h2><p>Đoạn<br>mới</p>',
                     '[caption id="1"]<img src="a.jpg" alt="Ảnh">[/caption]',
                     '<p>Tom &amp; Jerry</p>']:
            self.assertEqual(self.roundtrip(html), html)

    def test_placeholders_hide_attributes(self):
        out, _ = t.protect('<a href="https://example.com/x" class="y">link</a>')
        self.assertNotIn("href", out)
        self.assertIn("link", out)


class Slug(unittest.TestCase):
    def test_slugify_ascii(self):
        self.assertEqual(t.slugify("Bitcoin Hits $100K: What's Next?"), "bitcoin-hits-100k-what-s-next")

    def test_slugify_accents_and_empty(self):
        self.assertEqual(t.slugify("Économie crypto en 2026"), "economie-crypto-en-2026")
        self.assertEqual(t.slugify("!!!"), "post")


class Vietnamese(unittest.TestCase):
    def test_detects_vietnamese(self):
        self.assertTrue(t._has_vietnamese("Giá Bitcoin tăng mạnh"))
        self.assertFalse(t._has_vietnamese("Bitcoin price surges"))


if __name__ == "__main__":
    unittest.main()


class AddedText(unittest.TestCase):
    """Bản dịch chỉ được dịch, không thêm chữ (lỗi thật đã gặp trên site 12/2026)."""

    def test_added_year(self):
        self.assertIsNotNone(t._added_text("Cổ phiếu Tesla giảm trong phiên 7/12.", "2023年12月7日、テスラの株価は下落。", "ja"))
        self.assertIsNone(t._added_text("Sau lần cắt ngày 3/1/2001, quỹ giảm 41%.", "2001年1月3日の利下げ後、41%下落。", "ja"))

    def test_question_answered(self):
        self.assertIsNotNone(t._added_text("Robotec.ai làm gì?", "Robotec.ai は、自動取引ロボットを提供しています。", "ja"))
        self.assertIsNone(t._added_text("Robotec.ai làm gì?", "Robotec.aiは何をしているのか？", "ja"))

    def test_repetition(self):
        x = "SpaceXは、スターリンクのグローバル展開と、軌道上にデータセンターを建設するなど、"
        self.assertIsNotNone(t._added_text("SpaceX hướng tới sao Hỏa.", x * 4, "ja"))

    def test_japanese_without_kana(self):
        self.assertIsNotNone(t._added_text("Đà chậm lại rõ nhất trong vài tháng gần đây. Phiên 8/12, S&P 500 giảm 1,02%, xuống 7.222,54 điểm. Mức này thấp hơn nhiều so với đỉnh 52 tuần.", "最近数月来，这一趋势明显放缓。12月8日，标普500指数下跌1.02%，收于7,222.54点。该水平远低于52周高点7,844.52点，但仍高于52周低点6,316.91点。", "ja"))
        self.assertIsNone(t._added_text("Phí giao ngay, Phí futures, Phí nạp tiền, Phí rút tiền", "即時手数料、先物手数料、入金手数料、出金手数料", "ja"))

    def test_good_translation_passes(self):
        self.assertIsNone(t._added_text("Giá Bitcoin tăng 5% trong năm 2025.", "Bitcoin price rose 5% in 2025.", "en"))


class AddedText2(unittest.TestCase):
    def test_url_added(self):
        self.assertIsNotNone(t._added_text("Giá Solana hồi lên 60 USD.", "Solana price rebounds to $60. https://www.coindesk.com/markets/2024/07/15/x/", "en"))

    def test_prompt_leak(self):
        self.assertIsNotNone(t._added_text("Doanh thu quý tăng 45% lên 13,38 tỷ USD.", "问题：标签错位：缺少[‘&’]。请返回完整修正后的翻译。", "zh"))

    def test_big_number_not_year(self):
        self.assertIsNone(t._added_text("Có khoảng 1.900 khách hàng lớn, 20 triệu thùng dầu.", "拥有约1900家大客户，每日约2000万桶石油。", "zh"))

    def test_question_as_topic_ok(self):
        self.assertIsNone(t._added_text("Vì sao Michael Saylor gây tranh cãi?", "マイケル・セイラーが論争を引き起こした理由", "ja"))


class Faithful(unittest.TestCase):
    def test_lost_code(self):
        self.assertIsNotNone(t._added_text("Huawei Ascend 950 cạnh tranh với H200 của Nvidia.", "Huawei Ascend 950 competes with Nvidia chips.", "en"))
        self.assertIsNone(t._added_text("Bitcoin2X gồm những gì?", "비트코인2X에는 무엇이 포함되어 있나요?", "ko"))
        self.assertIsNone(t._added_text("Fed công bố quyết định lúc 14h ngày 9/12.", "FRBは12月9日14時に決定を発表する。", "ja"))

    def test_length(self):
        self.assertIsNotNone(t._added_text("Toàn bộ nội dung được đăng tải trên Nền tảng bao gồm bài phân tích, tin tức thị trường, biểu đồ giá, dữ liệu on-chain và đánh giá dự án chỉ nhằm mục đích tham khảo.", "内容仅供参考。", "zh"))
        self.assertIsNotNone(t._added_text("Giá Bitcoin hôm nay tăng rất mạnh.", "Bitcoin price surged strongly today as institutional investors poured billions into spot ETFs, while analysts warned that the rally could fade quickly if the Federal Reserve keeps rates higher for longer than markets expect.", "en"))


class Musts(unittest.TestCase):
    """Cụm bắt buộc: ngày, giờ, tên riêng, mã (khoá bằng kiểm tra, không để model tự đổi)."""

    def test_dates_times_names(self):
        m = dict(t._musts("Fed công bố lúc 14h ngày 9/12, tức 2h sáng 10/12. Huawei cạnh tranh với H200 của Nvidia.", "ja"))
        self.assertEqual(m["9/12"], "12月9日")
        self.assertEqual(m["10/12"], "12月10日")
        self.assertEqual(m["14h"], "14:00")
        self.assertEqual(m["Nvidia"], "エヌビディア")
        self.assertEqual(m["H200"], "H200")

    def test_fraction_is_not_date(self):
        self.assertEqual(t._musts("Tỷ lệ 7/12 thành viên đồng ý.", "en"), [])

    def test_date_formats(self):
        self.assertEqual(t._fmt_date(7, 12, None, "en"), "December 7")
        self.assertEqual(t._fmt_date(3, 1, 2001, "ko"), "2001년 1월 3일")
        self.assertEqual(t._fmt_date(None, 9, 2007, "es"), "septiembre de 2007")

    def test_sentences(self):
        # không tách trong cặp thẻ, không tách sau "TP."
        self.assertEqual(len(t._sentences("Giá tăng 5%. <g1>Ông A nói. Rồi đi.</g1> TP. HCM mưa.")), 3)



class EnglishSource(unittest.TestCase):
    """22/12/2026: tiếng Anh là ngôn ngữ gốc của bài viết."""

    def setUp(self):
        t.STRICT_EN = True

    def tearDown(self):
        t.STRICT_EN = False

    def test_amounts_hint(self):
        h = lambda s, lang: dict(x.split(" → ") for x in t._amounts_hint_en(s, lang).split("; ") if x)  # noqa: E731
        self.assertEqual(h("$63.61 billion", "vi"), {"63.61 billion": "63,61 tỷ"})
        self.assertEqual(h("$63.61 billion", "ja"), {"63.61 billion": "636億1,000万"})
        self.assertEqual(h("up to $1.2T", "vi"), {"1.2 T": "1,2 nghìn tỷ"})
        self.assertEqual(h("from 2025 to $2 billion", "es"), {"2 billion": "2.000 millones"})
        self.assertEqual(h("the B200 and 5M users", "vi"), {})

    def test_lost_amounts(self):
        self.assertTrue(t._lost_amounts("Cloud: $20.91 billion", "クラウド：4,000億ドル", "ja"))
        self.assertTrue(t._lost_amounts("about $68 billion", "khoảng 6,8 tỷ USD", "vi"))
        self.assertFalse(t._lost_amounts("Cloud: $20.91 billion", "クラウド：209億1,000万ドル", "ja"))
        self.assertFalse(t._lost_amounts("about $68 billion", "unos 68.000 millones de dólares", "es"))
        self.assertFalse(t._lost_amounts("over $1 billion", "plus d'un milliard de dollars", "fr"))

    def test_left_english(self):
        src = "Micron revenue hit a record, so why did shares still fall? Just the Links explains"
        self.assertTrue(t._untranslated_en(src, "ミクロンは記録的だが、なぜ株価は still 下落したのか", "ja"))
        self.assertFalse(t._untranslated_en(src, "Doanh thu Micron lập kỷ lục, sao cổ phiếu vẫn giảm? Just the Links giải thích", "vi"))

    def test_translated_names(self):
        for w in ("North Korea", "Ethereum Foundation"):
            self.assertEqual([m for m in t._musts(f"Funds from {w} moved", "vi", "en") if m[0] == w], [])
        self.assertEqual(t._musts("a near-900-page proof in Q3", "vi", "en"), [])


if __name__ == "__main__":
    unittest.main()


class EchoSource(unittest.TestCase):
    """Model trả nguyên văn câu tiếng Việt ngắn (<= 40 ký tự) thì phải bị trả lại, không được coi là đã dịch."""

    def test_short_echo_rejected(self):
        src = "Hyperliquid kiếm tiền giỏi đến mức nào?"
        calls = []

        def fake(messages, **k):
            calls.append(1)
            return '{"translations": ["%s"]}' % (src if len(calls) == 1 else "Hyperliquid 賺錢能力有多強？")

        old = t._chat
        t._chat = fake
        try:
            self.assertEqual(t.translate_text(src, "zh-tw"), "Hyperliquid 賺錢能力有多強？")
            self.assertEqual(len(calls), 2)
        finally:
            t._chat = old


class ReviewRules(unittest.TestCase):
    """Quy tắc rút từ đợt soát tay 19/12: đổi số tiền và cụm cố định hay dịch sai."""
    def amt(self, text, lang):
        return dict(x.split(" → ") for x in t._amounts_hint(text, lang).split("; ") if x)

    def test_amounts_scale(self):
        want = {"en": "3 trillion", "zh": "3万亿", "zh-tw": "3兆", "ja": "3兆", "ko": "3조", "es": "3 billones", "pt": "3 trilhões", "fr": "3\u202f000 milliards"}
        for lang, w in want.items():
            self.assertEqual(self.amt("mất 3.000 tỷ USD", lang)["3.000 tỷ"], w, lang)

    def test_amounts_decimal_and_range(self):
        self.assertEqual(self.amt("thu 8,873 tỷ USD", "ja")["8,873 tỷ"], "88億7,300万")
        self.assertEqual(self.amt("6,109 triệu ETH", "zh")["6,109 triệu"], "610.9万")
        self.assertEqual(self.amt("từ 14 đến 17 tỷ USD", "ko"), {"14 tỷ": "140억", "17 tỷ": "170억"})
        self.assertEqual(self.amt("1,35 nghìn tỷ USD", "es")["1,35 nghìn tỷ"], "1,35 billones")

    def test_amounts_absent(self):
        for s in ("750.000 người dùng", "triệu phú", "ngày 7/12", "giá 46.000 USD"):
            self.assertEqual(t._amounts_hint(s, "ja"), "", s)
        self.assertEqual(t._amounts_hint("lẻ 1,234567 triệu", "ja"), "")  # lẻ dưới một vạn: không gợi ý

    def test_terms_only_when_present(self):
        self.assertIn("au comptant", t._gloss("fr", "ETF ether giao ngay"))
        self.assertNotIn("DeftBlock", t._gloss("ja", "Bitcoin tăng giá"))

    def test_foundation_vs_fund(self):
        self.assertIn("イーサリアム財団", t._gloss("ja", "Justin Drake của Quỹ Ethereum"))
        self.assertNotIn("イーサリアム財団", t._gloss("ja", "các quỹ Ethereum hút tiền"))

    def test_earliest_only_for_dates(self):
        self.assertIn("muy pronto", t._gloss("es", "máy tính lượng tử sớm nhất tới năm 2029"))
        self.assertNotIn("muy pronto", t._gloss("es", "một trong những dự án sớm nhất của quỹ"))

    def test_cache_key_changes_only_for_rules(self):
        import hashlib
        old = lambda x: hashlib.sha1(f"{t.CACHE_SALT}|{t.MODEL}|vi|ja|text|{x}".encode()).hexdigest()
        self.assertEqual(t._cache_key("Bitcoin tăng giá", "ja", "text", "vi"), old("Bitcoin tăng giá"))
        self.assertNotEqual(t._cache_key("mất 3.000 tỷ USD", "ja", "text", "vi"), old("mất 3.000 tỷ USD"))

    def test_fix_known(self):
        h = "Nhận định của DeftBlock về việc OpenAI lùi ngày bán"
        self.assertEqual(t._fix_known("DeftBlockがOpenAIのAI機器販売日延期についての見解", h, "ja"), "OpenAIのAI機器販売日延期についてのDeftBlockの見解")
        good = "OpenAIの延期についてのDeftBlockの見解"
        self.assertEqual(t._fix_known(good, h, "ja"), good)
        self.assertEqual(t._fix_known("估值1,2500億美元", "định giá 1.250 tỷ USD", "zh-tw"), "估值1.25兆美元")
        self.assertEqual(t._fix_known("約5,8000億ドル", "khoảng 5.800 tỷ USD", "ja"), "約5兆8,000億ドル")
        # giá trị không khớp bản gốc: không tự sửa, để bước kiểm tra cỡ số bắt
        self.assertEqual(t._fix_known("1,8800萬枚", "1,88 triệu BTC", "zh-tw"), "1,8800萬枚")
