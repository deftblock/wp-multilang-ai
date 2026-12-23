"""Dịch nội dung WordPress (tiếng Việt -> en/zh/ko/ja) bằng Qwen 3 chạy trên Ollama.

Nguyên tắc giữ cấu trúc: mọi thẻ HTML, comment Gutenberg, shortcode [..] và URL
được thay bằng ký hiệu ⟦n⟧ trước khi gửi cho model; model chỉ thấy chữ. Sau khi dịch,
kiểm tra đủ và đúng số ký hiệu rồi mới ghép lại. Thiếu/thừa ký hiệu -> dịch lại.
"""
from __future__ import annotations

import hashlib
import html as _html
import json
import os
import re
import sqlite3
import time
import unicodedata
import urllib.request
from decimal import Decimal

OLLAMA_URL = "http://127.0.0.1:11434/api/chat"
MODEL = "qwen3:30b-a3b-instruct-2507-q4_K_M"  # đổi theo máy: "model" trong worker.json
NUM_CTX = 16384                               # đổi theo máy: "num_ctx" trong worker.json

LANG_NAMES = {
    "en": "English",
    "zh": "Simplified Chinese (简体中文)",
    "ko": "Korean (한국어)",
    "ja": "Japanese (日本語)",
    "zh-tw": "Traditional Chinese (繁體中文, Taiwan usage)",
    "es": "Spanish (Español)",
    "pt": "Portuguese (Português, Brazilian usage)",
    "ru": "Russian (Русский)",
    "tr": "Turkish (Türkçe)",
    "de": "German (Deutsch)",
    "fr": "French (Français)",
    "vi": "Vietnamese",
    "auto": "foreign-language (English, Chinese or other)",  # tin của plugin Theo dõi tin: nguồn nhiều ngôn ngữ
}

# Thuật ngữ giữ nhất quán (tiếng Việt -> theo ngôn ngữ). Giữ ngắn: model đã biết phần lớn.
GLOSSARY = {
    "en": {"tiền điện tử": "cryptocurrency", "tiền mã hóa": "crypto", "sàn giao dịch": "exchange",
           "token hóa": "tokenization", "tài sản token hóa": "tokenized assets", "vốn hóa": "market cap",
           "khối lượng giao dịch": "trading volume", "sàn phi tập trung": "decentralized exchange (DEX)",
           "sàn tập trung": "centralized exchange (CEX)", "ví": "wallet", "phí gas": "gas fee"},
    "zh": {"tiền điện tử": "加密货币", "sàn giao dịch": "交易所", "token hóa": "代币化", "vốn hóa": "市值",
           "khối lượng giao dịch": "交易量", "ví": "钱包"},
    "ko": {"tiền điện tử": "암호화폐", "sàn giao dịch": "거래소", "token hóa": "토큰화", "vốn hóa": "시가총액",
           "khối lượng giao dịch": "거래량", "ví": "지갑"},
    "vi": {"exchange": "sàn giao dịch", "market cap": "vốn hóa", "trading volume": "khối lượng giao dịch",
           "wallet": "ví", "spot ETF": "ETF giao ngay", "whale": "cá voi", "bull market": "thị trường tăng giá",
           "bear market": "thị trường giảm giá", "tokenization": "token hóa", "stablecoin": "stablecoin"},
    "ja": {"tiền điện tử": "暗号資産", "sàn giao dịch": "取引所", "token hóa": "トークン化", "vốn hóa": "時価総額",
           "khối lượng giao dịch": "取引高", "ví": "ウォレット"},
    "zh-tw": {"tiền điện tử": "加密貨幣", "sàn giao dịch": "交易所", "token hóa": "代幣化", "vốn hóa": "市值",
              "khối lượng giao dịch": "交易量", "ví": "錢包"},
    "es": {"tiền điện tử": "criptomonedas", "sàn giao dịch": "exchange", "token hóa": "tokenización", "vốn hóa": "capitalización de mercado",
           "khối lượng giao dịch": "volumen de operaciones", "ví": "billetera"},
    "pt": {"tiền điện tử": "criptomoedas", "sàn giao dịch": "corretora", "token hóa": "tokenização", "vốn hóa": "capitalização de mercado",
           "khối lượng giao dịch": "volume de negociação", "ví": "carteira"},
    "ru": {"tiền điện tử": "криптовалюта", "sàn giao dịch": "биржа", "token hóa": "токенизация", "vốn hóa": "рыночная капитализация",
           "khối lượng giao dịch": "объём торгов", "ví": "кошелёк"},
    "tr": {"tiền điện tử": "kripto para", "sàn giao dịch": "borsa", "token hóa": "tokenizasyon", "vốn hóa": "piyasa değeri",
           "khối lượng giao dịch": "işlem hacmi", "ví": "cüzdan"},
    "de": {"tiền điện tử": "Kryptowährung", "sàn giao dịch": "Börse", "token hóa": "Tokenisierung", "vốn hóa": "Marktkapitalisierung",
           "khối lượng giao dịch": "Handelsvolumen", "ví": "Wallet"},
    "fr": {"tiền điện tử": "cryptomonnaie", "sàn giao dịch": "plateforme d'échange", "token hóa": "tokenisation", "vốn hóa": "capitalisation boursière",
           "khối lượng giao dịch": "volume d'échanges", "ví": "portefeuille"},
}

# Thuật ngữ thị trường bổ sung (docs/prompt-dich-tu-nhien.md, 14/12/2026): gộp vào GLOSSARY
_GLOSSARY_ADD = {
    "en": {"nến tuần": "weekly candle", "nến xanh": "green candle", "nến đỏ": "red candle", "nhịp hồi": "rebound",
           "chốt lời": "profit-taking", "thanh lý": "liquidation", "đòn bẩy": "leverage",
           "hợp đồng vĩnh cửu": "perpetual futures", "dòng tiền vào": "inflows", "dòng tiền ra": "outflows",
           "phe bò": "bulls", "phe gấu": "bears", "diều hâu": "hawkish", "bồ câu": "dovish", "ETF giao ngay": "spot ETF",
           "cá voi": "whale"},
    "zh": {"nến tuần": "周K线", "nến xanh": "阳线", "nến đỏ": "阴线", "nhịp hồi": "反弹", "chốt lời": "获利了结",
           "thanh lý": "爆仓", "đòn bẩy": "杠杆", "hợp đồng vĩnh cửu": "永续合约", "dòng tiền vào": "资金流入",
           "dòng tiền ra": "资金流出", "diều hâu": "鹰派", "bồ câu": "鸽派", "ETF giao ngay": "现货ETF", "cá voi": "巨鲸",
           "halving": "减半", "stablecoin": "稳定币", "staking": "质押"},
    "zh-tw": {"nến tuần": "週K線", "nến xanh": "陽線", "nến đỏ": "陰線", "nhịp hồi": "反彈", "chốt lời": "獲利了結",
              "thanh lý": "爆倉", "đòn bẩy": "槓桿", "hợp đồng vĩnh cửu": "永續合約", "dòng tiền vào": "資金流入",
              "dòng tiền ra": "資金流出", "diều hâu": "鷹派", "bồ câu": "鴿派", "ETF giao ngay": "現貨ETF", "cá voi": "巨鯨",
              "halving": "減半", "stablecoin": "穩定幣", "staking": "質押"},
    "ja": {"nến tuần": "週足", "nến xanh": "陽線", "nến đỏ": "陰線", "nhịp hồi": "反発", "chốt lời": "利益確定",
           "thanh lý": "清算", "đòn bẩy": "レバレッジ", "hợp đồng vĩnh cửu": "無期限先物", "dòng tiền vào": "資金流入",
           "dòng tiền ra": "資金流出", "diều hâu": "タカ派", "bồ câu": "ハト派", "ETF giao ngay": "現物ETF",
           "cá voi": "クジラ", "halving": "半減期", "stablecoin": "ステーブルコイン", "staking": "ステーキング"},
    "ko": {"nến tuần": "주봉", "nến xanh": "양봉", "nến đỏ": "음봉", "nhịp hồi": "반등", "chốt lời": "차익 실현",
           "thanh lý": "청산", "đòn bẩy": "레버리지", "hợp đồng vĩnh cửu": "무기한 선물", "dòng tiền vào": "순유입",
           "dòng tiền ra": "순유출", "diều hâu": "매파", "bồ câu": "비둘기파", "ETF giao ngay": "현물 ETF", "cá voi": "고래",
           "halving": "반감기", "stablecoin": "스테이블코인", "staking": "스테이킹"},
    "es": {"nến tuần": "vela semanal", "nến xanh": "vela verde", "nhịp hồi": "rebote", "chốt lời": "toma de beneficios",
           "thanh lý": "liquidación", "đòn bẩy": "apalancamiento", "hợp đồng vĩnh cửu": "futuros perpetuos",
           "dòng tiền vào": "entradas de capital", "dòng tiền ra": "salidas de capital", "diều hâu": "halcón",
           "bồ câu": "paloma", "ETF giao ngay": "ETF al contado", "cá voi": "ballena"},
    "pt": {"nến tuần": "candle semanal", "nến xanh": "candle verde", "nhịp hồi": "repique", "chốt lời": "realização de lucros",
           "thanh lý": "liquidação", "đòn bẩy": "alavancagem", "hợp đồng vĩnh cửu": "contratos perpétuos",
           "dòng tiền vào": "entradas", "dòng tiền ra": "saídas", "ETF giao ngay": "ETF à vista", "cá voi": "baleia"},
    "ru": {"nến tuần": "недельная свеча", "nến xanh": "зелёная свеча", "nhịp hồi": "отскок", "chốt lời": "фиксация прибыли",
           "thanh lý": "ликвидация", "đòn bẩy": "кредитное плечо", "hợp đồng vĩnh cửu": "бессрочные фьючерсы",
           "dòng tiền vào": "приток средств", "dòng tiền ra": "отток средств", "diều hâu": "ястребиный",
           "bồ câu": "голубиный", "ETF giao ngay": "спотовый ETF", "cá voi": "кит", "halving": "халвинг",
           "stablecoin": "стейблкоин"},
    "tr": {"nến tuần": "haftalık mum", "nến xanh": "yeşil mum", "nhịp hồi": "toparlanma", "chốt lời": "kâr realizasyonu",
           "thanh lý": "likidasyon", "đòn bẩy": "kaldıraç", "hợp đồng vĩnh cửu": "süresiz vadeli işlemler",
           "diều hâu": "şahin", "bồ câu": "güvercin", "ETF giao ngay": "spot ETF", "cá voi": "balina"},
    "de": {"nến tuần": "Wochenkerze", "nến xanh": "grüne Kerze", "nhịp hồi": "Erholung", "chốt lời": "Gewinnmitnahmen",
           "thanh lý": "Liquidation", "đòn bẩy": "Hebel", "hợp đồng vĩnh cửu": "Perpetual Futures",
           "dòng tiền vào": "Zuflüsse", "dòng tiền ra": "Abflüsse", "ETF giao ngay": "Spot-ETF", "cá voi": "Wal"},
    "fr": {"nến tuần": "bougie hebdomadaire", "nến xanh": "bougie verte", "nhịp hồi": "rebond",
           "chốt lời": "prises de bénéfices", "thanh lý": "liquidation", "đòn bẩy": "effet de levier",
           "hợp đồng vĩnh cửu": "contrats perpétuels", "dòng tiền vào": "entrées de capitaux",
           "dòng tiền ra": "sorties de capitaux", "diều hâu": "faucon", "bồ câu": "colombe",
           "ETF giao ngay": "ETF au comptant", "cá voi": "baleine"},
}
for _l, _t in _GLOSSARY_ADD.items():
    GLOSSARY.setdefault(_l, {}).update(_t)
GLOSSARY["fr"]["vốn hóa"] = "capitalisation"

# Lỗi lặp lại khi người kiểm tra soát tay 25 bản dịch (19/12/2026, 100% bản có lỗi): cụm cố định hay bị dịch sai nghĩa.
# Khoá có chữ hoa ở đầu ("Quỹ Ethereum") chỉ khớp đúng chữ hoa: "quỹ Ethereum" (quỹ ETF) là thứ khác.
_REVIEW_TERMS = {
    "Nhận định của DeftBlock về": {
        "en": "DeftBlock's take on …", "ja": "…についてのDeftBlockの見解 (topic first, as a noun phrase)",
        "zh": "DeftBlock对…的看法", "zh-tw": "DeftBlock對…的看法", "ko": "…에 대한 DeftBlock의 견해",
        "es": "Análisis de DeftBlock sobre …", "pt": "Análise da DeftBlock sobre …", "fr": "Analyse de DeftBlock sur …",
        "ru": "Мнение DeftBlock о …", "tr": "DeftBlock'un … hakkındaki değerlendirmesi", "de": "DeftBlock-Einschätzung zu …"},
    "giao ngay": {
        "en": "spot (not futures, not immediate)", "ja": "現物", "zh": "现货", "zh-tw": "現貨", "ko": "현물", "es": "al contado",
        "pt": "à vista", "fr": "au comptant (never « à terme »)", "ru": "спотовый", "tr": "spot", "de": "Spot"},
    "Quỹ Ethereum": {
        "en": "Ethereum Foundation", "ja": "イーサリアム財団", "zh": "以太坊基金会", "zh-tw": "以太坊基金會", "ko": "이더리움 재단",
        "es": "Fundación Ethereum", "pt": "Fundação Ethereum", "fr": "Fondation Ethereum", "ru": "Ethereum Foundation",
        "tr": "Ethereum Vakfı", "de": "Ethereum Foundation"},
    "sớm nhất": {
        "en": "at the earliest", "ja": "早くても", "zh": "最早", "zh-tw": "最早", "ko": "빨라야", "es": "como muy pronto (never «como máximo»)",
        "pt": "no mínimo em / não antes de", "fr": "au plus tôt", "ru": "не раньше", "tr": "en erken", "de": "frühestens"},
    "tiền hạt giống": {
        "en": "pre-seed", "ja": "プレシード", "zh": "种子前轮", "zh-tw": "種子前輪", "ko": "프리시드", "es": "presemilla", "pt": "pré-seed",
        "fr": "pré-amorçage", "ru": "pre-seed", "tr": "tohum öncesi", "de": "Pre-Seed"},
    "văn phòng gia đình": {
        "en": "family office", "ja": "ファミリーオフィス", "zh": "家族办公室", "zh-tw": "家族辦公室", "ko": "패밀리 오피스", "es": "family office",
        "pt": "family office", "fr": "family office", "ru": "family office", "tr": "aile ofisi", "de": "Family Office"},
    "quỹ đầu tư quốc gia": {
        "en": "sovereign wealth fund", "ja": "政府系ファンド", "zh": "主权财富基金", "zh-tw": "主權財富基金", "ko": "국부펀드", "es": "fondo soberano",
        "pt": "fundo soberano", "fr": "fonds souverain", "ru": "суверенный фонд", "tr": "ulusal varlık fonu", "de": "Staatsfonds"},
    "nhà đầu tư góp vốn": {
        "en": "limited partners (LPs)", "ja": "出資者（LP）", "zh": "有限合伙人（LP）", "zh-tw": "有限合夥人（LP）", "ko": "출자자(LP)", "es": "inversores partícipes (LP)",
        "pt": "investidores cotistas (LPs)", "fr": "investisseurs souscripteurs (LP)", "de": "Kapitalgeber (LPs)"},
    "Danh sách Thực thể": {
        "en": "Entity List", "ja": "エンティティリスト", "zh": "实体清单", "zh-tw": "實體清單", "ko": "수출통제 명단(Entity List)", "es": "Lista de Entidades",
        "pt": "Lista de Entidades", "fr": "Liste des entités", "de": "Entity List"},
    "Thượng nghị sĩ": {
        "en": "Senator", "ja": "上院議員", "zh": "参议员", "zh-tw": "參議員", "ko": "상원의원", "es": "senador / senadora", "pt": "senador / senadora",
        "fr": "sénateur / sénatrice", "ru": "сенатор", "tr": "Senatör", "de": "Senator / Senatorin"},
    "Hạ nghị sĩ": {
        "en": "Representative", "ja": "下院議員", "zh": "众议员", "zh-tw": "眾議員", "ko": "하원의원", "es": "congresista", "pt": "deputado / deputada",
        "fr": "représentant / représentante", "de": "Abgeordneter / Abgeordnete"},
    "Bộ trưởng Tư pháp": {
        "en": "Attorney General", "ja": "司法長官", "zh": "司法部长", "zh-tw": "司法部長", "ko": "법무장관", "es": "fiscal general", "pt": "procurador-geral",
        "fr": "procureur général", "de": "Justizminister"},
    "Bộ Ngoại giao Mỹ": {
        "en": "US State Department", "ja": "米国務省", "zh": "美国国务院", "zh-tw": "美國國務院", "ko": "미 국무부", "es": "Departamento de Estado de EE. UU.",
        "pt": "Departamento de Estado dos EUA", "fr": "département d'État américain", "de": "US-Außenministerium"},
    "chip lậu": {
        "en": "smuggled chips", "ja": "密輸チップ", "zh": "走私芯片", "zh-tw": "走私晶片", "ko": "밀수 칩", "es": "chips de contrabando",
        "pt": "chips contrabandeados", "fr": "puces de contrebande", "de": "geschmuggelte Chips"},
    "nhà khởi công": {
        "en": "housing starts", "ja": "住宅着工件数", "zh": "新屋开工", "zh-tw": "新屋開工", "ko": "주택 착공", "es": "viviendas iniciadas",
        "pt": "construções residenciais iniciadas", "fr": "mises en chantier", "de": "Baubeginne"},
    "lớp 1": {
        "en": "layer 1", "ja": "レイヤー1", "zh": "Layer 1", "zh-tw": "Layer 1", "ko": "레이어1", "es": "capa 1", "pt": "camada 1", "fr": "couche 1", "de": "Layer 1"},
    "lớp 2": {
        "en": "layer 2", "ja": "レイヤー2", "zh": "Layer 2", "zh-tw": "Layer 2", "ko": "레이어2", "es": "capa 2", "pt": "camada 2", "fr": "couche 2", "de": "Layer 2"},
}
for _k, _v in _REVIEW_TERMS.items():
    for _l, _t in _v.items():
        GLOSSARY.setdefault(_l, {})[_k] = _t


def _has_term(key: str, text: str) -> bool:
    """Cụm của _REVIEW_TERMS có trong bản gốc (khoá viết hoa ở đầu: khớp đúng chữ hoa; khoá thường: không phân biệt)."""
    if key == "sớm nhất":  # chỉ khi là mốc thời gian ("sớm nhất vào tháng 3"), không phải "một trong những dự án sớm nhất"
        return bool(re.search(r"sớm nhất (?:là |tới |cũng |phải |vào |từ )*(?:vào|tới|đến|từ|cuối|đầu|giữa|năm|tháng|quý|ngày|tuần|\d)", text.lower()))
    return key in text if key[:1].isupper() else key in text.lower()


# Số tiền / số lượng đi với nghìn tỷ, tỷ, triệu: tính sẵn cách viết đúng ở ngôn ngữ đích, model chỉ chép lại. 19/12: 5-19% bài
# đang đăng sai cỡ số (tiếng Anh thấp nhất, Hàn cao nhất) vì model tự đổi đơn vị ("3.000 tỷ" -> "3000亿").
_AMT_NUM = r"\d{1,3}(?:\.\d{3})+(?:,\d+)?|\d+(?:,\d+)?"
_AMT_RE = re.compile(r"(?<![\d.,])(?:(" + _AMT_NUM + r")\s*(?:đến|tới|-|–)\s*)?(" + _AMT_NUM + r")\s*(nghìn tỷ|ngàn tỷ|nghìn tỉ|tỷ|tỉ|triệu)(?!\w)", re.I)
_AMT_UNIT = {"nghìn tỷ": 10 ** 12, "ngàn tỷ": 10 ** 12, "nghìn tỉ": 10 ** 12, "tỷ": 10 ** 9, "tỉ": 10 ** 9, "triệu": 10 ** 6}


def _dec(v: Decimal, dec: str, sep: str) -> str:
    """Viết số thập phân với dấu thập phân `dec`, dấu ngăn nghìn `sep` (bỏ số 0 thừa)."""
    s = format(v.normalize(), "f")
    i, _, f = s.partition(".")
    i = re.sub(r"(?<=\d)(?=(?:\d{3})+$)", sep, i) if sep else i
    return i + (dec + f if f else "")


def _fmt_amount(v: Decimal, lang: str) -> str | None:
    """Giá trị -> cách viết ở ngôn ngữ đích, vd. 1.424.000.000 -> "$"-không kèm: en 1.424 billion, ja 14億2,400万, zh 14.24亿."""
    e6, e8, e9, e12 = Decimal(10 ** 6), Decimal(10 ** 8), Decimal(10 ** 9), Decimal(10 ** 12)
    if lang == "zh":
        return _dec(v / e12, ".", "") + "万亿" if v >= e12 else _dec(v / e8, ".", "") + "亿" if v >= e8 else _dec(v / 10 ** 4, ".", "") + "万"
    if lang == "zh-tw":
        return _dec(v / e12, ".", ",") + "兆" if v >= e12 else _dec(v / e8, ".", ",") + "億" if v >= e8 else _dec(v / 10 ** 4, ".", ",") + "萬"
    if lang in ("ja", "ko"):
        if v % 10 ** 4:
            return None  # lẻ dưới một vạn: để model viết, kiểm tra số như cũ
        units, sp = (("兆", "億", "万"), "") if lang == "ja" else (("조", "억", "만"), " ")
        n, out = int(v), []
        for size, u in zip((10 ** 12, 10 ** 8, 10 ** 4), units):
            if n >= size:
                out.append(f"{n // size:,}{u}")
                n %= size
        return sp.join(out)
    if lang == "vi":
        return _dec(v / e12, ",", ".") + " nghìn tỷ" if v >= e12 else _dec(v / e9, ",", ".") + " tỷ" if v >= e9 else _dec(v / e6, ",", ".") + " triệu"
    if lang == "en":
        return _dec(v / e12, ".", ",") + " trillion" if v >= e12 else _dec(v / e9, ".", ",") + " billion" if v >= e9 else _dec(v / e6, ".", ",") + " million"
    if lang == "es":  # billón = 10^12; nghìn triệu = "1.000 millones"
        if v >= e12:
            return _dec(v / e12, ",", ".") + (" billones" if v >= 2 * e12 else " billón" if v == e12 else " billones")
        return _dec(v / e6, ",", ".") + (" millón" if v == e6 else " millones")
    if lang == "pt":
        for size, one, many in ((e12, " trilhão", " trilhões"), (e9, " bilhão", " bilhões"), (e6, " milhão", " milhões")):
            if v >= size:
                return _dec(v / size, ",", ".") + (many if v >= 2 * size else one)
    if lang == "fr":
        for size, one, many in ((e9, " milliard", " milliards"), (e6, " million", " millions")):
            if v >= size:
                return _dec(v / size, ",", "\u202f") + (many if v >= 2 * size else one)
    return None


_JA_TAKE_RE = re.compile(r"^DeftBlock(?:が|の|は)、?(.{2,}?)(?:に)?(?:ついて|関する)の?(?:見解|分析|考察|評価)(?:を述べる)?。?$")
_BAD_COMMA_RE = re.compile(r"(?<![\d.,])(\d{1,3}),(\d{4})\s?(亿|億|억|万|萬|만)")
_SMALL_UNIT = {"亿": 10 ** 8, "億": 10 ** 8, "억": 10 ** 8, "万": 10 ** 4, "萬": 10 ** 4, "만": 10 ** 4}


def _fix_known(out: str, plain_in: str, lang: str) -> str:
    """Hai lỗi có khuôn cố định mà model vẫn lặp lại dù đã dặn (thử 19/12): tự sửa, không gọi AI.
    - ja "DeftBlockがXについての見解" (sai ngữ pháp) -> "XについてのDeftBlockの見解";
    - zh/ja/ko "1,2500億" (dấu phẩy sai chỗ) -> "1.25兆", chỉ khi giá trị đúng bằng một số của bản gốc."""
    if lang == "ja" and plain_in.startswith("Nhận định của DeftBlock về"):
        m = _JA_TAKE_RE.match(out)
        if m and "DeftBlock" not in m[1]:
            out = f"{m[1]}についてのDeftBlockの見解"
    if lang in ("zh", "zh-tw", "ja", "ko") and _BAD_COMMA_RE.search(out):
        good = {x.split(" → ")[1] for x in _amounts_hint(plain_in, lang).split("; ") if x}

        def sub(m: re.Match) -> str:
            w = _fmt_amount(Decimal(m[1] + m[2]) * _SMALL_UNIT[m[3]], lang)
            return w if w in good else m.group(0)
        out = _BAD_COMMA_RE.sub(sub, out)
    return out


def _amounts_hint(text: str, lang: str) -> str:
    """"214 triệu → 2.14亿; 3.000 tỷ → 3万亿" cho mọi số tiền / số lượng lớn trong đoạn gốc tiếng Việt."""
    out: dict[str, str] = {}
    for m in _AMT_RE.finditer(text or ""):
        unit = _AMT_UNIT[m[3].lower()]
        for num in (m[1], m[2]):
            if not num:
                continue
            w = _fmt_amount(Decimal(num.replace(".", "").replace(",", ".")) * unit, lang)
            if w:
                out[f"{num} {m[3]}"] = w
    return "; ".join(f"{k} → {v}" for k, v in out.items())


# Bản gốc tiếng Anh: "$63.61 billion", "$1.2T", "1.5-2 million". Chữ tắt một ký tự (B/M/T) chỉ nhận khi có $ đứng trước.
_AMT_EN_RE = re.compile(r"(?<![\w.,])(?P<cur>[$€£¥]\s?)?(?:(?P<a>\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)\s*(?:to|-|–)\s*[$€£¥]?)?"
                        r"(?P<b>\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:\.\d+)?)(?:[\s-]*(?P<u>trillion|billion|million|bn|mn|tn)|(?P<s>[TBM]))(?!\w)", re.I)
_AMT_EN_UNIT = {"trillion": 10 ** 12, "tn": 10 ** 12, "t": 10 ** 12, "billion": 10 ** 9, "bn": 10 ** 9, "b": 10 ** 9,
                "million": 10 ** 6, "mn": 10 ** 6, "m": 10 ** 6}


def _amounts_en(text: str) -> list[tuple[str, Decimal]]:
    """[(chữ trong bản gốc, giá trị)] cho số tiền / số lượng lớn viết kiểu Anh."""
    out = []
    for m in _AMT_EN_RE.finditer(text or ""):
        if m["s"] and not m["cur"]:
            continue
        unit = _AMT_EN_UNIT[(m["u"] or m["s"]).lower()]
        for g in ("a", "b"):
            num = m[g]
            if num and not (g == "a" and re.fullmatch(r"(?:19|20)\d\d", num)):  # "from 2025 to $2 billion": 2025 là năm
                out.append((f"{num} {m['u'] or m['s']}", Decimal(num.replace(",", "")) * unit))
    return out


def _amounts_hint_en(text: str, lang: str) -> str:
    out = {}
    for w, v in _amounts_en(text):
        x = _fmt_amount(v, lang)
        if x:
            out[w] = x
    return "; ".join(f"{k} → {v}" for k, v in out.items())


_UNIT_VALS = {
    "vi": {"nghìn tỷ": 12, "ngàn tỷ": 12, "tỷ": 9, "tỉ": 9, "triệu": 6, "nghìn": 3, "ngàn": 3},
    "es": {"billones": 12, "billón": 12, "mil millones": 9, "millones": 6, "millón": 6, "mil": 3},
    "pt": {"trilhões": 12, "trilhão": 12, "bilhões": 9, "bilhão": 9, "mil milhões": 9, "milhões": 6, "milhão": 6, "mil": 3},
    "fr": {"billions": 12, "billion": 12, "milliards": 9, "milliard": 9, "millions": 6, "million": 6, "mille": 3},
    "ja": {"兆": 12, "億": 8, "万": 4}, "zh": {"万亿": 12, "兆": 12, "亿": 8, "万": 4}, "zh-tw": {"兆": 12, "億": 8, "萬": 4, "万": 4},
}


def _lost_amounts(plain_in: str, plain_out: str, lang: str) -> list[str]:
    """Số tiền lớn của bản gốc tiếng Anh không có trong bản dịch (22/12: "$20.91 billion" -> "4,000億ドル"). So theo giá trị, cho phép
    làm tròn 2%; chỉ báo khi không số nào × đơn vị nào trong bản dịch bằng giá trị đó, nên cách viết khác không bị bắt oan."""
    units = _UNIT_VALS.get(lang)
    src = _amounts_en(plain_in)
    if not units or not src:
        return []
    comma = lang in ("vi", "es", "pt", "fr")
    norm = lambda x: re.sub(r"[.\s\u00a0\u202f]", "", x).replace(",", ".") if comma else re.sub(r"[,\s]", "", x)  # noqa: E731
    low, vals = plain_out.lower(), set()
    here = [10 ** e for u, e in units.items() if u in low] + [1]
    for x in re.findall(r"\d+(?:[.,\u00a0\u202f ]\d+)*", plain_out):
        try:
            n = float(norm(x))
        except ValueError:
            continue
        vals |= {n * u for u in here}
    if lang in ("ja", "zh", "zh-tw"):  # 636億1,000万, 1兆2,000億
        for m in re.finditer(r"(?:([\d,.]+)\s*兆)?(?:([\d,.]+)\s*[億亿])?(?:([\d,.]+)\s*[万萬])?", plain_out):
            if m[0]:
                try:
                    vals.add(sum(float(g.replace(",", "")) * u for g, u in zip(m.groups(), (1e12, 1e8, 1e4)) if g))
                except ValueError:
                    pass
    if re.search(r"半|half|một nửa|rưỡi|medio|meio|demi", low):
        return []
    # Số nhỏ tròn hay viết bằng chữ ("un milliard", "deux millions"): không bắt
    small = lambda w: re.fullmatch(r"\d|1[0-2]", w.split(" ")[0])  # noqa: E731
    return [w for w, v in src if not small(w) and not any(abs(x - float(v)) <= 0.02 * float(v) for x in vals)]


# Từ nối tiếng Anh còn sót giữa câu đã dịch ("なぜ株価は still 下落"): bản gốc tiếng Anh, chữ thường, có trong bản gốc
_EN_LEFT_RE = re.compile(r"(?<![\w'’/.-])(?:still|however|because|which|while|although|though|whether|despite|according|therefore|the|and|but|with|from|"
                         r"their|its|itself|themselves|himself|herself|this|that|these|those|would|could|should|have|has|been|was|were|will)(?![\w'’/.-])")

# Thẻ inline có cặp mở/đóng -> <gN>…</gN> (model được dời cùng chữ); còn lại -> <xN/> (giữ chỗ).
INLINE = {"a", "strong", "b", "em", "i", "u", "s", "span", "code", "mark", "sup", "sub", "abbr", "small"}
PROTECT = re.compile(
    r"<!--.*?-->"                       # comment (kể cả <!-- wp:... -->)
    r"|<[^<>]+>"                        # thẻ HTML
    r"|\[/?[a-zA-Z_][\w-]*(?:[\s/][^\[\]]*)?\]"  # shortcode [ten …] (không bắt link markdown [https://…])
    r"|https?://[^\s<>\"'\[\]()]+(?:\([^\s<>\"'()]*\)[^\s<>\"'\[\]()]*)*"  # URL trần (ngoặc đơn chỉ khi cân)
    r"|&lt;|&gt;"                       # entity giữ nguyên; entity khác đổi thành ký tự (xem _unescape)
    r"|%[a-z][a-z_]+%|\{[a-z_]+\}"        # biến Rank Math %sitename%, {ten} (≥2 chữ: không bắt nhầm "%s%" trong "%s%s")
    r"|%(?:\d+\$)?[sd]",                   # biến sprintf %s %d %1$s
    re.S,
)
TAG_RE = re.compile(r"</?g\d+>|<x\d+/>")


class TranslateError(Exception):
    pass


class Progress:
    """Tiến độ việc đang dịch. worker.py đặt tổng (số ký tự chữ cần dịch) khi bắt đầu việc và đọc
    snapshot() từ luồng phụ để báo về trang "Máy dịch AI". Đếm theo ký tự đã dịch xong (sau
    protect(), bỏ thẻ), nên dịch lại vì sai thẻ không làm tăng tiến độ."""

    def __init__(self):
        self.start(0)

    def start(self, total: int, part: str = ""):
        self.total, self.done, self.part = int(total), 0, part
        self.calls = self.retries = self.tokens = self.polished = self.cached = 0
        self.gen_secs = 0.0
        self.chat_t0 = None  # lần gọi model đang chạy bắt đầu lúc nào

    def tick(self, protected: str):
        self.done += len(TAG_RE.sub("", protected or ""))

    def snapshot(self) -> dict:
        d = {"part": self.part, "done": min(self.done, self.total), "total": self.total,
             "calls": self.calls, "retries": self.retries, "cached": self.cached}
        if self.gen_secs > 0:
            d["tps"] = round(self.tokens / self.gen_secs, 1)
        t0 = self.chat_t0
        if t0:
            d["chat"] = round(time.time() - t0)
        return d


PROGRESS = Progress()


def plain_len(text: str) -> int:
    """Số ký tự chữ sẽ gửi cho model (cùng cách đếm với Progress.tick), để tính tổng của một việc."""
    if not text:
        return 0
    p, _ = protect(text)
    return len(TAG_RE.sub("", p))


AMP = "\x00amp"  # khoá trong bảng thẻ: nguồn có &amp; -> restore mã hoá lại & trần
_ENTITY = re.compile(r"&(?:[a-zA-Z][a-zA-Z0-9]*|#\d+|#x[0-9a-fA-F]+);")


def _unescape(html: str, saved: dict) -> str:
    """Entity trong chữ (&amp; &nbsp; &#8217;…) -> ký tự thật, để model không làm rơi thẻ giữ chỗ giữa từ
    (S&amp;P 500 -> S<x1/>P bị model viết lại thành S&P). Chỉ áp dụng ngoài thẻ HTML; &lt; &gt; giữ nguyên."""
    parts = re.split(r"(<!--.*?-->|<[^<>]+>)", html, flags=re.S)
    for i in range(0, len(parts), 2):
        def one(m):
            tok = m.group(0)
            if tok in ("&lt;", "&gt;"):
                return tok
            if tok == "&amp;":
                saved[AMP] = "1"
            ch = _html.unescape(tok)
            return tok if ch == tok else ch
        parts[i] = _ENTITY.sub(one, parts[i])
    return "".join(parts)


def protect(html: str):
    """Trả (chữ có thẻ giả, bảng thẻ thật). Thẻ inline mở/đóng ghép thành cặp gN."""
    saved: dict[str, str] = {}
    html = _unescape(html, saved)
    stack: list[tuple[str, str]] = []  # (tên thẻ, id)
    n = [0]

    def new_id(prefix):
        n[0] += 1
        return f"{prefix}{n[0]}"

    def sub(m):
        tok = m.group(0)
        tm = re.match(r"<(/?)([a-zA-Z][a-zA-Z0-9]*)\b[^>]*?(/?)>$", tok)
        if tm and tm.group(2).lower() in INLINE and not tm.group(3):
            name = tm.group(2).lower()
            if not tm.group(1):
                gid = new_id("g")
                stack.append((name, gid))
                saved[f"<{gid}>"] = tok
                return f"<{gid}>"
            for i in range(len(stack) - 1, -1, -1):
                if stack[i][0] == name:
                    gid = stack.pop(i)[1]
                    saved[f"</{gid}>"] = tok
                    return f"</{gid}>"
        xid = new_id("x")
        saved[f"<{xid}/>"] = tok
        return f"<{xid}/>"

    out = PROTECT.sub(sub, html)
    # Gộp các <xN/> đứng liền nhau (chỉ cách nhau khoảng trắng) thành một thẻ
    def merge(m):
        toks = re.findall(r"<x\d+/>|\s+", m.group(0))
        first = re.search(r"<x\d+/>", m.group(0)).group(0)
        saved[first] = "".join(saved.get(t, t) for t in toks)
        for t in toks:
            if t != first and t in saved:
                del saved[t]
        return first
    out = re.sub(r"<x\d+/>(?:\s*<x\d+/>)+", merge, out)
    # Thẻ mở không có thẻ đóng: đổi thành giữ chỗ đơn
    for name, gid in stack:
        out = out.replace(f"<{gid}>", f"<{gid}x/>")
        saved[f"<{gid}x/>"] = saved.pop(f"<{gid}>")
    return out, saved


def restore(text: str, saved: dict) -> str:
    if saved.get(AMP):  # nguồn viết &amp;: & trần trong bản dịch (ngoài thẻ giữ chỗ) mã hoá lại
        text = re.sub(r"&(?!(?:[a-zA-Z][a-zA-Z0-9]*|#\d+|#x[0-9a-fA-F]+);)", "&amp;", text)
    return re.sub(r"</?g\d+x?/?>|<x\d+/>|<g\d+x/>", lambda m: saved.get(m.group(0), m.group(0)), text)


# Góp ý của bước kiểm tra cho lần dịch lại (worker đặt trong lúc làm một việc, xem do_job)
FEEDBACK: list[str] = []


# Bộ nhớ đệm đoạn đã dịch đạt (qua mọi kiểm tra của translate_text): việc thất bại / bị máy chủ trả lại chỉ dịch lại
# các đoạn chưa đạt thay vì cả bài (15/12: 632 việc lỗi + 159 lần trả lại trong 2 ngày, mỗi lần dịch lại từ đầu).
# Khoá theo model + ngôn ngữ + loại + nội dung đoạn; đổi CACHE_SALT khi đổi luật dịch để bỏ bản cũ.
CACHE_SALT = "3"
CACHE_PATH = os.path.expanduser("~/.cache/deftblock-worker/segments.sqlite")
CACHE_DAYS = 30
_CACHE = None


def _cache():
    global _CACHE
    if _CACHE is None:
        try:
            os.makedirs(os.path.dirname(CACHE_PATH), exist_ok=True)
            db = sqlite3.connect(CACHE_PATH, timeout=10)
            db.execute("CREATE TABLE IF NOT EXISTS seg (k TEXT PRIMARY KEY, v TEXT NOT NULL, t INTEGER NOT NULL)")
            db.execute("DELETE FROM seg WHERE t < ?", (int(time.time()) - CACHE_DAYS * 86400,))
            db.commit()
            _CACHE = db
        except Exception:  # noqa: BLE001 - không mở được bộ nhớ đệm: dịch bình thường
            _CACHE = False
    return _CACHE or None


def _cache_key(text: str, lang: str, kind: str, src: str) -> str:
    # Đoạn có thuật ngữ / số tiền theo quy tắc 19/12: khoá riêng, không lấy lại bản dịch cũ còn lỗi. Đoạn khác giữ khoá cũ.
    plain = TAG_RE.sub(" ", text)
    rule = "|r1" if src == "vi" and (any(_has_term(k, plain) for k in _REVIEW_TERMS) or _AMT_RE.search(plain)) else ""
    return hashlib.sha1(f"{CACHE_SALT}|{MODEL}|{src}|{lang}|{kind}|{text}{rule}".encode()).hexdigest()


def _loose(s: str) -> str:
    """Chữ và số liền nhau, chữ thường: so đoạn của worker (có thẻ) với đoạn trích trong góp ý của máy chủ (chữ thuần)."""
    return re.sub(r"[\W_]+", "", TAG_RE.sub("", _html.unescape(s or ""))).lower()


def _feedback_hits(text: str, cached: str) -> bool:
    """Góp ý của lần kiểm tra trước có thể nói về đoạn này: không dùng bản trong bộ nhớ đệm (phải dịch lại thật).
    Góp ý không trích đoạn (lỗi cấu trúc) hoặc đủ 8 dòng (có thể còn lỗi khác bị cắt bớt) -> không dùng bộ nhớ đệm."""
    if not FEEDBACK:
        return False
    if len(FEEDBACK) >= 8:
        return True
    a, b = _loose(text), _loose(cached)
    for line in FEEDBACK:
        if "| Source:" not in line:
            return True
        for part in line.split("|")[1:]:
            k, _, v = part.partition(":")
            v = _loose(v)[:30]
            if len(v) >= 6 and (v in a or v in b or (len(a) >= 6 and a[:30] in v) or (len(b) >= 6 and b[:30] in v)):
                return True
    return False


def _cache_get(text: str, lang: str, kind: str, src: str) -> str | None:
    db = _cache()
    if not db:
        return None
    try:
        row = db.execute("SELECT v FROM seg WHERE k=?", (_cache_key(text, lang, kind, src),)).fetchone()
    except Exception:  # noqa: BLE001
        return None
    if not row or _feedback_hits(text, row[0]):
        return None
    PROGRESS.cached += 1
    return row[0]


def _cache_put(text: str, lang: str, kind: str, src: str, out: str) -> None:
    db = _cache()
    if not db:
        return
    try:
        db.execute("INSERT OR REPLACE INTO seg (k, v, t) VALUES (?, ?, ?)", (_cache_key(text, lang, kind, src), out, int(time.time())))
        db.commit()
    except Exception:  # noqa: BLE001
        pass


def _chat(messages: list, temperature: float = 0.2, timeout: int = 600, fmt: str | dict | None = None,
          max_out: int | None = None, seed: int | None = None) -> str:
    body = {
        "model": MODEL,
        "stream": False,
        "think": False,
        "keep_alive": "30m",
        # num_predict: trần độ dài đầu ra theo độ dài đoạn gốc (model đôi khi sinh mãi không dừng tới hết timeout 10 phút).
        # Bản bị cắt sẽ trượt kiểm tra thẻ/độ dài và được thử lại ngay.
        "options": {"temperature": temperature, "seed": SEED if seed is None else seed, "num_ctx": NUM_CTX, "top_p": 0.9,
                    # Theo tin dài nhất của người dùng (bản gốc): lần thử lại có tin cuối là lời nhắc lỗi ngắn, tính theo nó
                    # thì bản dịch bị cắt cụt -> "không trả JSON hợp lệ" mãi (17/12)
                    "num_predict": max_out or max(256, int(max(len(m["content"]) for m in messages if m["role"] == "user") * 1.5) + 64)},
        "messages": messages,
    }
    if fmt:
        body["format"] = fmt
    req = urllib.request.Request(OLLAMA_URL, data=json.dumps(body).encode(), headers={"Content-Type": "application/json"})
    PROGRESS.chat_t0 = time.time()
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            resp = json.loads(r.read())
    finally:
        PROGRESS.chat_t0 = None
    PROGRESS.calls += 1
    if resp.get("eval_count") and resp.get("eval_duration"):  # tốc độ sinh chữ (token/giây) hiện trên trang quản trị
        PROGRESS.tokens += int(resp["eval_count"])
        PROGRESS.gen_secs += resp["eval_duration"] / 1e9
    out = resp["message"]["content"]
    if "</think>" in out:  # phòng khi dùng nhầm model có suy nghĩ
        out = out.rsplit("</think>", 1)[1]
    return out.strip()


# Văn phong theo ngôn ngữ đích (docs/prompt-dich-tu-nhien.md): giọng báo bản xứ, cách viết tiền, tiêu đề, dấu câu
STYLE = {
    "en": "Neutral international English as used by Reuters/CoinDesk. Headlines in sentence case (first word and proper nouns "
          "capitalized), no final period. "
          "Money: \"$4,000\", \"$1.2 billion\" (never \"4,000 USD\"). Ranges with an en dash: \"$3,700–$3,750\".",
    "zh": "简体中文财经新闻体（财新、华尔街见闻、Odaily）。标题简洁，不用句号。金额写\"4000美元\"\"12亿美元\"，不写USD。"
          "范围写\"3700至3750美元\"。外国人名有通用译名时用译名，否则保留原文。全文统一书面语。",
    "zh-tw": "繁體中文（台灣用語），參考鉅亨網、動區動趨。用台灣詞彙：聯準會、加密貨幣、穩定幣、軟體、網路、資訊、品質。"
             "引號用「」。金額寫「4,000美元」。不可出現簡體字或中國大陸用語。",
    "ja": "日本の経済ニュースの文体（日経、CoinPost）。本文はすべて常体（だ・である調）で統一し、です・ます調を混ぜない。"
          "見出しは体言止めまたは読点区切り、句点なし。金額は「4,000ドル」「12億ドル」。"
          "同じ種類の名前（取引所・企業）は一つの記事の中で表記を統一する。",
    "ko": "한국 경제 뉴스 문체(연합인포맥스, 코인데스크코리아). 본문은 '~했다/~이다' 평서체로 통일하고 '~해요/~합니다'를 섞지 않는다. "
          "제목은 간결하게, 마침표 없음. 금액은 \"4,000달러\", \"12억 달러\".",
    "es": "Español neutro de prensa financiera (Expansión, Cointelegraph en español). Titulares con mayúscula solo en la primera "
          "palabra y en los nombres propios. \"4.000 dólares\", \"12.000 millones de dólares\" (nunca \"billones\" para billion). Espacio antes de %.",
    "pt": "Português do Brasil, imprensa financeira (Valor, InfoMoney, Portal do Bitcoin). Títulos com maiúscula só na primeira "
          "palavra e nos nomes próprios. \"US$ 4.000\", \"US$ 1,2 bilhão\".",
    "ru": "Деловой новостной стиль (РБК, Интерфакс, ForkLog). Заголовки без точки. Кавычки «ёлочки». "
          "«4000 долларов», «1,2 млрд долларов». Без канцелярита и калек: не «является», «осуществляет», «в рамках».",
    "tr": "Türk ekonomi haberciliği üslubu (Bloomberg HT, Cointelegraph Türkçe). Başlıklarda nokta yok. \"4.000 dolar\", "
          "\"1,2 milyar dolar\". Cümleleri Türkçe söz dizimine göre kur (yüklem sonda).",
    "de": "Deutscher Finanzjournalismus (Handelsblatt, BTC-ECHO). Komposita statt Präpositionsketten (\"neunwöchige "
          "Verlustserie\", nicht \"Serie von 9 Wochen mit Rückgängen\"). \"4.000 US-Dollar\" im Fließtext. "
          "\"erstmals seit 10 Wochen\", nicht \"zum ersten Mal nach 10 Wochen\". Leerzeichen vor %.",
    "fr": "Presse financière française (Les Échos, Journal du Coin). Titres avec majuscule au premier mot et aux noms propres seulement. "
          "« 4 000 dollars », « 1,2 milliard de dollars ». Guillemets « », espaces insécables avant ; : ! ? %. "
          "Pas de calques comme « en direction de » : « en route vers », « se dirige vers ».",
    "vi": "Văn báo tài chính Việt Nam (VnExpress Kinh doanh, CafeF). Câu chủ động, không \"được … bởi\". "
          "\"4.000 USD\", \"1,2 tỷ USD\". Giữ thuật ngữ quen dùng: stablecoin, ETF, staking.",
}

# Thói quen câu chữ tiếng Việt không được mang sang bản dịch (chỉ khi bản gốc là tiếng Việt)
VI_HABITS = (
    "- Vietnamese habits that must NOT survive into the translation:\n"
    "  * emphasis/aspect words \"từng\" (once), \"vừa\" (just), \"đã … rồi\", \"đang\": translate them only when they carry "
    "real information; otherwise let the verb tense carry the timing (not \"had once exceeded\", just \"topped\");\n"
    "  * filler connectors at sentence start (\"Như vậy\", \"Theo đó\", \"Bên cạnh đó\", \"Ngoài ra\", \"Trong khi đó\", "
    "\"Cụ thể\"): use a natural connector of the target language, or none;\n"
    "  * Vietnamese generic labels used as synonyms (\"kim loại quý\" for gold, \"đồng tiền số 1\" for Bitcoin): name the "
    "actual thing (\"gold\", \"the metal\"), never a plural category;\n"
    "  * ranges \"3.700 đến 3.750\": use the target-language range convention;\n"
    "  * long stacked noun phrases and Vietnamese word order: restructure the sentence; passive \"bị/được\" -> active voice "
    "when the target language prefers it;\n"
    "  * \"Ông/Bà + name\" (\"Ông Lee\"): refer to the person the way the target-language press does (surname, full name or "
    "title: \"Lee\", \"李在明\", \"李大統領\", \"이 대통령\"); no \"Mr.\", \"先生\", \"氏\" for officials unless that is the norm "
    "(French \"M. Lee\" is fine). Refer to the same person the same way in the whole text.\n"
    "- Market jargon: use the term a markets desk of the target language uses, not a literal rendering: \"nến tuần\" = weekly "
    "candle, \"nến xanh/đỏ\" = green/red candle, \"mốc/ngưỡng\" = level/mark, \"vùng giá\" = range/area, \"nhịp hồi\" = "
    "rebound, \"đáy/đỉnh\" = bottom/peak, \"phe bò/phe gấu\" = bulls/bears, \"chốt lời\" = profit-taking, \"thanh lý\" = "
    "liquidation, \"đòn bẩy\" = leverage, \"diều hâu/bồ câu\" = hawkish/dovish.\n"
)


def _gloss_en(lang: str) -> dict:
    """Thuật ngữ khi bản gốc là tiếng Anh: sang tiếng Việt dùng thẳng GLOSSARY["vi"]; tiếng khác ghép qua mục tiếng Việt chung
    ("vốn hóa" -> market cap / 市值 => "market cap" -> 市值)."""
    if lang == "vi":
        return GLOSSARY["vi"]
    to_en, to = GLOSSARY.get("en", {}), GLOSSARY.get(lang, {})
    return {to_en[k]: v for k, v in to.items() if k in to_en and to_en[k].lower() != v.lower()}


def _gloss(lang: str, text: str | None, src: str = "vi") -> str:
    """Thuật ngữ cho lời dặn; có bản gốc thì chỉ các mục xuất hiện trong bản gốc (danh sách dài làm model tự chèn thuật ngữ
    không có trong bài, vd. thêm "半減期" vào câu không nói về halving)."""
    low = (text or "").lower()
    items = list((GLOSSARY.get(lang, {}) if src == "vi" else _gloss_en(lang)).items())
    # Từ khoá chính Rank Math của bài đang dịch (translate_post đặt): mỗi chỗ bản gốc có từ khoá thì bản dịch dùng đúng
    # một cụm, để Rank Math thấy từ khoá ở mô tả, đoạn mở đầu, tiêu đề phụ như bản gốc (18/12: bản dịch thua 4-8 điểm)
    items += [(k, v) for k, v in POST_TERMS.items() if POST_TERMS_LANG == lang]
    return "; ".join(f"{k} → {v}" for k, v in items
                     if text is None or (_has_term(k, text) if k in _REVIEW_TERMS
                                         else k.lower() in low if src == "vi" else re.search(rf"(?<!\w){re.escape(k.lower())}(?:s|es)?(?!\w)", low)))


# Việc bài viết / chuyên mục có bản gốc tiếng Anh: kiểm tra chặt như bản gốc tiếng Việt (worker.py bật theo từng việc).
# Mô tả coin tiếng Anh của CoinGecko (việc dữ liệu) vẫn theo luật cũ.
STRICT_EN = False

POST_TERMS: dict = {}
POST_TERMS_LANG = ""


def _system(lang: str, kind: str, src: str = "vi", text: str | None = None) -> str:
    # Thuật ngữ theo đúng tiếng của bản gốc (bản gốc tiếng Anh + thuật ngữ Việt làm model dịch nhầm sang tiếng Việt)
    gl = _gloss(lang, text, src) if src == "vi" or (src == "en" and STRICT_EN) else ""
    am = _amounts_hint(text, lang) if src == "vi" and text else _amounts_hint_en(text, lang) if src == "en" and STRICT_EN and text else ""
    style = STYLE.get(lang, "")
    return (
        f"You are a senior {LANG_NAMES[lang]} news editor at a crypto and finance publication. "
        f"Translate the user's {LANG_NAMES[src]} {kind} into {LANG_NAMES[lang]} so that a native reader would assume it was "
        f"written in {LANG_NAMES[lang]} from the start.\n"
        "Rules:\n"
        "- Output ONLY the translation, no notes, no quotes, no explanations.\n"
        "- The input contains placeholder tags: paired tags like <g3>…</g3> (formatting or links) and empty tags like <x7/> "
        "(fixed elements). Keep every tag exactly once with the same name. Move a paired tag together with the words it wraps "
        "so the translation reads naturally. Keep <xN/> tags in the same relative position. Never invent, drop or rename tags.\n"
    ) + (
        # Viết lại tự do + thói quen tiếng Việt: chỉ model mạnh (máy Claude, POLISH bật). Qwen 30B được cho viết lại thì
        # hay đổi nghĩa (thử 14/12/2026: "nhịp hồi" thành "Rückgang", "năm tệ nhất" thành "năm ít biến động nhất").
        "- Translate meaning, not words: inside each sentence reorder clauses, change the part of speech and restructure freely "
        "so it reads like native financial journalism. Never change the facts.\n"
        + (VI_HABITS if src == "vi" and lang != "vi" else "") if POLISH else
        "- Natural, fluent, journalistic style; keep paragraph breaks.\n"
    ) + (
        "- Keep the value of numbers, prices, dates and percentages (write digits, in the target-language number format). "
        "Keep tickers (BTC, ETH…), product and company names, model numbers and code as they are. "
        "Names of coins, tokens, blockchains and crypto exchanges: when a required spelling is given below (e.g. Bitcoin → "
        "比特币), write exactly that standard local name; every other coin, token, blockchain or exchange name stays in its "
        "original Latin spelling, never translated or transliterated by you (an invented transliteration is an error).\n"
        "- Consistency: one register, one way of writing money, units and names from the first line to the last; never mix "
        "polite and plain styles. Write each name the same way every time it appears.\n"
        "- The input may be just a heading or a short label: translate only those words, never answer, explain or continue it. "
        "Headlines must read like real headlines of the target language.\n"
        "- Be faithful: keep exactly the meaning of every sentence; do not drop, merge, soften, strengthen or reinterpret "
        "anything. Claims keep their exact strength, especially in headlines: \"rẻ nhất\" (cheapest) stays \"cheapest\", never "
        "\"best time\", \"record low\" or \"lowest ever\"; \"có thể\" (may) stays a hedge. "
        "Keep every person, company, organization, product and place name the same entity, never replaced. Person, company "
        "and organization names: when a required spelling is given below, write exactly that standard local name; otherwise "
        "keep the original spelling as in the input (never make up your own transliteration). Place names: the usual name in "
        "the target language. Coin, token and exchange names: the required local name below, otherwise the original.\n"
        "- Translate ONLY what is in the input. Never add anything that is not there: no extra sentences, summaries, background, "
        "answers, opinions, explanations or definitions of terms (even if a reader might need them), years, dates, numbers or names. A date without a year (e.g. 7/12) stays without a year.\n"
        "- If the input is a question, the output is the same question in the target language (ending with a question mark), "
        "never its answer.\n"
    ) + (f"- Style: {style}\n" if style else "") + (f"- Terminology: {gl}\n" if gl else "") + (
        f"- Large numbers, already converted for you; copy these values exactly and add the currency in the target style: {am}\n"
        if am else "") + (
        "- A reviewer found these problems in an earlier translation of this content. Do not repeat them "
        "(they may concern other parts of the text):\n" + "\n".join(f"  * {x}" for x in FEEDBACK[:8]) + "\n"
        if FEEDBACK else "")


# Bước biên tập lại (bản gốc tiếng Việt, đoạn văn bài viết): đọc bản gốc + bản dịch đã qua kiểm tra, viết lại cho tự nhiên.
# Bản biên tập phải qua đúng các kiểm tra của bản dịch và giữ đủ các số; trượt -> giữ bản dịch.
LEAN = False  # dịch gọn cả bài một lần gọi (lean.py), worker.py bật cho máy Claude
POLISH = False  # worker.py bật cho máy Claude ("polish" trong worker.json); Qwen 30B biên tập hay đổi nghĩa (thử 14/12/2026)
POLISH_MIN = 60  # ký tự chữ tối thiểu của đoạn gốc (tiêu đề, nhãn ngắn không biên tập)
POLISH_KINDS = {"article body", "summary", "category description", "description on a crypto data page"}


def _polish_system(lang: str, text: str) -> str:
    style = STYLE.get(lang, "")
    gl = _gloss(lang, text)
    return (
        f"You are a native {LANG_NAMES[lang]} copy editor at a crypto and finance news site. The user sends JSON with the "
        f"Vietnamese source paragraph (\"source\") and its {LANG_NAMES[lang]} draft translation (\"draft\"). Rewrite the draft "
        f"so it reads as if a {LANG_NAMES[lang]} financial journalist wrote it originally.\n"
        "Fix: word order, sentence rhythm and connectors that follow Vietnamese; literal renderings of Vietnamese emphasis "
        "words (từng, vừa, đã…rồi), filler connectors (Như vậy, Theo đó, Bên cạnh đó) and idioms; market terms a "
        "markets desk of this language would not use; inconsistent register, number or currency format. You may merge or "
        "split sentences inside the paragraph and reorder clauses.\n"
        "Do not: change any fact, number, date, name, ticker or quotation; add or remove information; add years, links, "
        "background, explanations of terms or opinions; strengthen or weaken any claim; add, drop or rename placeholder tags (<gN>…</gN>, <xN/>) - keep each exactly once, paired "
        "tags still wrapping the same words. If the draft is already natural and correct, return it unchanged.\n"
        "Reply with JSON only: {\"text\": \"<edited paragraph>\"}\n"
    ) + (f"Style: {style}\n" if style else "") + (f"Terminology: {gl}\n" if gl else "")


# Số lớn (>= 3 chữ số, bỏ dấu phân cách) của bản gốc tiếng Việt phải còn trong bản dịch chữ Latin/Kirin.
# Bỏ số đi với triệu/tỷ/nghìn (đổi đơn vị: 2.500 tỷ -> 2.5 trillion). Tiếng Trung/Nhật/Hàn đổi đơn vị 万/億/만: không kiểm.
_BIG_RE = re.compile(r"(?<![\d.,])\d{1,3}(?:[.,\u00a0\u202f ]\d{3})+(?:[.,]\d+)?(?![\d])|(?<![\d.,])\d{3,}(?:[.,]\d+)?(?![\d])")
_UNIT_AFTER_RE = re.compile(r"\s*(?:triệu|tỷ|tỉ|nghìn|ngàn|vạn)", re.I)
NUM_CHECK_LANGS = {"en", "es", "pt", "ru", "tr", "de", "fr", "vi"}


_UNIT_AFTER_EN_RE = re.compile(r"[\s-]*(?:(?:thousand|million|billion|trillion|bn|mn|tn)\b|[KMBT]\b)", re.I)


def _big(s: str, src: bool = False, lang: str = "vi") -> set:
    out = set()
    for m in _BIG_RE.finditer(s):
        if src and (_UNIT_AFTER_EN_RE if lang == "en" else _UNIT_AFTER_RE).match(s, m.end()):
            continue
        n = re.sub(r"[.,\u00a0\u202f ]", "", m.group(0))
        if len(n) >= 3:
            out.add(n)
    return out


def _lost_nums(plain_in: str, plain_out: str, lang: str, src: str) -> list:
    """Số lớn của bản gốc không còn trong bản dịch. Số thập phân viết thêm / bớt số 0 (287,6 USD -> $287.60) vẫn là số đó."""
    have = _big(plain_out)
    same = lambda a, b: a.startswith(b) and 0 < len(a) - len(b) <= 2 and not a[len(b):].strip("0")  # noqa: E731
    lost = [n for n in _big(plain_in, src=True, lang=src) - have if not any(same(o, n) for o in have)]
    if lost and src == "en":
        flat = {re.sub(r"\D", "", x) for x in _NUM_RE.findall(plain_out)}  # cả số ngắn: $100.50 -> 100,5
        lost = [n for n in lost if not any(same(n, o) and len(n) > 3 for o in flat)
                # 250,000 -> 250 nghìn / 250 mil / 250 тыс.
                and not (n.endswith("000") and re.search(rf"(?<!\d){n[:-3]}\s*(?:nghìn|ngàn|mil|bin|тыс|Tsd|tausend|mille)\b", plain_out, re.I))]
    return sorted(lost)


_NUM_RE = re.compile(r"\d+(?:[.,\u00a0\u202f ]\d+)*")


def _nums(s: str) -> list[str]:
    """Các số trong chuỗi, bỏ dấu phân cách (4,000 = 4.000 = 4 000 = 4000) để so bản dịch và bản biên tập."""
    return sorted(re.sub(r"[.,\u00a0\u202f ]", "", n) for n in _NUM_RE.findall(TAG_RE.sub(" ", s)))


def _check_marks(src: str, out: str):
    a = sorted(TAG_RE.findall(src))
    b = sorted(TAG_RE.findall(out))
    if a != b:
        miss = [x for x in set(a) if a.count(x) > b.count(x)]
        extra = [x for x in set(b) if b.count(x) > a.count(x)]
        raise TranslateError(f"thẻ lệch: thiếu {miss[:5]} thừa {extra[:5]}")
    # cặp gN phải mở trước đóng và lồng đúng
    st = []
    for tg in TAG_RE.findall(out):
        if tg.startswith("</"):
            if not st or st[-1] != tg[2:-1]:
                raise TranslateError(f"thẻ lồng sai ở {tg}")
            st.pop()
        elif not tg.endswith("/>"):
            st.append(tg[1:-1])


# Ngôn ngữ chữ Latin cũng dùng â ê ô (être, você, hâlâ…): với các tiếng này chỉ tính chữ RIÊNG của tiếng Việt
LATIN_DIACRITIC_LANGS = {"es", "pt", "fr", "de", "tr"}


def _has_vietnamese(s: str, lang: str | None = None) -> bool:
    if lang in LATIN_DIACRITIC_LANGS:
        return bool(re.search(r"[ăđơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ]", s, re.I))
    return bool(re.search(r"[ăâđêôơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ]", s, re.I))


_WORD_RE = re.compile(r"[^\W\d_]+")


def _vi_left(src: str, out: str, lang: str | None = None) -> bool:
    """Bản dịch còn tiếng Việt, không tính tên riêng chép nguyên từ bản gốc (từ viết hoa có trong nguồn,
    ví dụ tên tác giả "Trần Minh Khôi" phải giữ nguyên trong mọi ngôn ngữ)."""
    names = {w for w in _WORD_RE.findall(src) if w[:1].isupper()}
    rest = _WORD_RE.sub(lambda m: "" if m.group(0) in names or m.group(0).lower() in _LOAN_WORDS else m.group(0), out)
    return _has_vietnamese(rest, lang)


# Chữ mượn tiếng Pháp dùng bình thường trong tiếng Anh / Đức… có â ê ô nhưng không phải tiếng Việt sót lại
# (15/12: "raison d'être" làm bài #107860 thất bại 4 lần)
_LOAN_WORDS = {"être", "rôle", "crème", "fête", "côte", "bête", "tête", "maître", "hôtel", "dépôt", "côté", "pâté", "château",
               "forêt", "entrepôt", "bientôt", "plutôt", "aussitôt", "fenêtre", "prêt", "arrêt", "intérêt", "conquête", "enquête",
               "même", "dôme", "contrôle", "diplôme", "symptôme", "théâtre", "âge", "bâtiment", "flâneur", "gâteau"}


def _fix_tags(s: str) -> str:
    """Sửa thẻ giả model viết sai: <x3>, </x4/>, < x5 /> -> <xN/>; < g2 >, < / g2 > -> <g2>, </g2>.
    Dấu ngoặc toàn khổ ＜g32＞…＜／g32＞ (tiếng Nhật/Trung, 17/12) -> dấu thường."""
    s = re.sub(r"[＜〈《]\s*([/／]?)\s*([gx]\d+)\s*([/／]?)\s*[＞〉》]", lambda m: "<" + ("/" if m.group(1) else "") + m.group(2)
               + ("/" if m.group(3) else "") + ">", s)
    s = re.sub(r"<\s*/?\s*(x\d+)\s*/?\s*>", r"<\1/>", s)
    return re.sub(r"<\s*(/?)\s*(g\d+)\s*>", r"<\1\2>", s)


def _missing_pairs(src: str, out: str) -> set:
    """Các cặp <gN> của nguồn mà bản dịch làm mất thẻ mở hoặc thẻ đóng (17/12: model hay bỏ riêng </gN> ở zh/ja,
    trước đây chỉ tính cặp mất thẻ mở nên phương án cuối không cứu được)."""
    ids = set(re.findall(r"<(g\d+)>", src))
    return {g for g in ids if out.count(f"<{g}>") != src.count(f"<{g}>") or out.count(f"</{g}>") != src.count(f"</{g}>")}


def _rewrap_pairs(src: str, out: str, miss) -> str:
    """Bọc lại các cặp <gN>…</gN> bị rơi: chữ bên trong cặp ở bản gốc (không lồng thẻ khác) còn đúng một lần trong bản
    dịch (ngoài thẻ) thì bỏ thẻ lẻ còn sót của cặp đó rồi bọc thẻ quanh chữ. Không tìm thấy hay thấy nhiều lần: để nguyên."""
    for g in sorted(miss):
        m = re.search(rf"<{g}>([^<]+)</{g}>", src)
        if not m or src.count(f"<{g}>") != 1:
            continue
        inner = m.group(1).strip()
        bare = re.sub(rf"</?{g}>", "", out)
        if len(inner) < 2 or bare.count(inner) != 1:
            continue
        i = bare.index(inner)
        # chữ nằm trong một thẻ khác (giữa "<" và ">") thì không bọc
        if bare.rfind("<", 0, i) > bare.rfind(">", 0, i):
            continue
        out = bare[:i] + f"<{g}>" + inner + f"</{g}>" + bare[i + len(inner):]
    return out


# Năm 19xx/20xx đứng riêng (không phải một phần của số lớn như 2000万, 1,960, 2.000)
YEAR_RE = re.compile(r"(?<![\d.,])(?:19|20)\d\d(?![\d.,]*\d)(?!\s*(?:万|萬|亿|億|만|억|천|千|百|%|ドル|美元|달러))")
KANA_RE = re.compile(r"[\u3040-\u30ff]")
HAN_RE = re.compile(r"[\u3400-\u9fff]")
# Câu hỏi không có dấu "?" ở tiếng Nhật/Hàn/Trung (…か。 …까? …吗)
Q_END_RE = re.compile(r"(?:か|かな|の|だろう|でしょう|까|까요|나요|는가|은가|가|니|吗|呢|么|嗎)\s*[。.．]?\s*$")
# Bản gốc tự nói về dịch / thẻ / nhãn (chữ giao diện quản trị…): chữ "翻译", "タグ"… trong bản dịch là đúng.
# "giao dịch" (trade) và "dịch vụ" (service) không phải "dịch" (translate)
LEAK_OK_RE = re.compile(r"(?<!giao )(?<!Giao )\bdịch\b(?! vụ)|\bthẻ\b|\btags?\b|\btab\b|\bnhãn\b|placeholder|translat", re.I)
# Tiêu đề kiểu "Lý do…", "Tác động của…" (cách dịch câu hỏi thành cụm danh từ, không phải câu trả lời)
TOPIC_END_RE = re.compile(r"(?:理由|原因|影響|影响|方法|とは|이유|영향|방법|란|이란|\bwhy\b.*|\bhow\b.*)\s*[。.]?\s*$", re.I)
URL_RE = re.compile(r"https?://[^\s<>\"')]+|www\.[a-z0-9-]+\.[a-z]{2,}[^\s<>\"')]*", re.I)
# Chữ của lời nhắc nội bộ (thẻ giữ chỗ, yêu cầu sửa bản dịch) lọt vào bản dịch
# "タグ"/"태그" chỉ tính khi đứng riêng: インスタグラム (Instagram), データグループ, ハッシュタグ, 해시태그 không phải lời nhắc (17/12)
LEAK_RE = re.compile(r"标签|標籤|(?<![\u30a1-\u30fa\u30fc])タグ(?![\u30a1-\u30fa\u30fc])|(?<![\uac00-\ud7af])태그|placeholder|<\s*/?\s*[gx]\d|翻译|翻譯|翻訳|번역|traducci|tradução|traduction|Übersetzung|\bçeviri(?:si|ler|leri|men|mi)?\b|\btranslation\b", re.I)

LIST_ECHO_RE = re.compile(r"\[\s*['\"]|\[\s*\]")


# Mã/tên có cả chữ và số (H200, GPT-6.2, BN254, EMA200, BLS12-381…): phải giữ nguyên trong bản dịch
CODE_RE = re.compile(r"(?<![\w-])(?=[A-Za-z0-9.-]*[A-Za-z])(?=[A-Za-z0-9.-]*\d)[A-Za-z0-9][A-Za-z0-9.-]*[A-Za-z0-9](?![\w-])")
# Độ dài bản dịch / bản gốc thường gặp (ký tự CJK + số từ chữ cái), đo trên bản dịch thật của site
LEN_RATIO = {"en": 0.84, "zh": 1.34, "zh-tw": 1.34, "ja": 2.06, "ko": 1.84}
SIZE_RE = re.compile(r"[\u3040-\u30ff\u3400-\u9fff\uac00-\ud7af]|[^\W\d_\u3040-\u30ff\u3400-\u9fff\uac00-\ud7af]+")
# Số + đơn vị (14h, 8h30, 10x, 51GB, 5km…) được đổi cách viết theo ngôn ngữ: không bắt giữ nguyên
# Số kèm đơn vị: đơn vị được dịch / viết theo ngôn ngữ đích (160-bit -> 160비트, 6.000MW -> 6 000 МВт), không bắt buộc
# chép nguyên; phần số vẫn được kiểm tra riêng (_big). 15/12: «160-bit», «6.000MW» làm hỏng bài sau 4 lần thử.
UNIT_RE = re.compile(r"^\d{1,3}(?:[.,]\d{3})*(?:[.,]\d+)?-?(?:h\d*|x|k|m|b|t|gb|mb|tb|kb|kg|km|cm|mm|nm|ms|s|pm|am|p|th|st|nd|rd"
                     r"|bit|bits|byte|bytes|mw|gw|kw|tw|mwh|gwh|kwh|twh|w|v|ghz|mhz|khz|hz|gbps|mbps|tbps|ha|l|ml|t|tons?)$", re.I)


def _size(s: str) -> int:
    return len(SIZE_RE.findall(s))


# Bản gốc tiếng Anh: các cụm có số được dịch ("Q4", "10-year", "1980s", "3rd", "30bn"), không phải mã phải chép nguyên
_EN_SOFT_CODE_RE = re.compile(r"^(?:Q[1-4]|[1-4]Q|[1-4]Q\d{2,4}|Q[1-4]-Q[1-4]|H[12]|[12]H|FY\d{2,4}|(?:mid|early|late|pre|post|sub|non|near|nearly|end|over|under|about|top)-\d.*"
                              r"|\d[\d.,]*(?:-[A-Za-z]+)+|\d[\d.,]*(?:s|st|nd|rd|th|x|bn|mn|tn|k|m|b|t|bps|bp|pc|am|pm|h|hr|hrs|min|yr|mo)"
                              r"|\d+-\d+[a-z]*)$", re.I)
_EN_LEAK_OK_RE = re.compile(r"translat|\btag|\blabel|placeholder|\btabs?\b", re.I)
_EN_WORDS: set | None = None


def _en_words() -> set:
    """Từ điển tiếng Anh của máy (macOS): tên trùng từ thường (Choice, Bullish, Wall Street) không bắt giữ nguyên chữ."""
    global _EN_WORDS
    if _EN_WORDS is None:
        try:
            with open("/usr/share/dict/words", encoding="utf-8") as f:
                _EN_WORDS = {w.strip().lower() for w in f}
        except OSError:
            _EN_WORDS = set()
    return _EN_WORDS


def _en_name_ok(name: str) -> bool:
    """Tên trong danh sách có chắc là tên riêng khi gặp trong câu tiếng Anh không (có số, viết hoa giữa chữ, hoặc có từ
    không nằm trong từ điển). Địa danh có tên theo ngôn ngữ đích: không bắt."""
    if name in _EN_PLACES or name.split()[-1] in _PLACE_TAIL or name.split()[-1] in _EN_ORG_TAIL:
        return False
    if re.search(r"\d", name) or re.search(r"[a-z][A-Z]", name):
        return True
    words = _en_words()
    if not words:
        return name in _TICKERS or name in LOCAL_NAMES
    return any(w.lower() not in words and not (w.lower().endswith("s") and w.lower()[:-1] in words)
               for w in re.findall(r"[A-Za-z]{2,}", name))


# Tổ chức / nước có tên theo ngôn ngữ đích ("Ethereum Foundation" -> "Quỹ Ethereum", "North Korea" -> "Triều Tiên")
_EN_ORG_TAIL = {"Korea", "Kingdom", "States", "Union", "Foundation", "Association", "Committee", "Commission", "Department", "Ministry",
                "Senate", "Congress", "Court", "Council", "Institute", "University", "Reserve", "Agency", "Authority", "Bureau", "Act",
                "Memecoin", "Memecoins", "Stablecoin", "Stablecoins", "Altcoin", "Altcoins"}
_EN_PLACES = {"Abu Dhabi", "Costa Rica", "Buenos Aires", "Hong Kong", "Singapore", "Dubai", "Wall Street", "Capitol Hill", "Cayman Islands",
              "New York", "Hawaii", "Washington", "London", "Tokyo", "Seoul", "Beijing", "Shanghai", "Taiwan", "Las Vegas"}


def _low_words(s: str) -> int:
    """Số từ viết thường: đoạn tiếng Anh thật sự có câu chữ (không chỉ tên riêng, mã)."""
    return len(re.findall(r"(?<![^\W\d_])[a-z]{2,}(?![^\W\d_])", s))


def _untranslated_en(plain_in: str, plain_out: str, lang: str) -> str:
    """Bản gốc tiếng Anh trả nguyên văn, hoặc bản tiếng Việt không có chữ có dấu nào."""
    if _low_words(plain_in) < 4:
        return ""
    if _norm(plain_out) == _norm(plain_in) or (lang == "vi" and not _has_vietnamese(plain_out)):
        return f"bản dịch không có chữ {LANG_NAMES.get(lang, lang)}: chưa dịch, phải dịch sang {LANG_NAMES.get(lang, lang)}"
    # Trong ngoặc kép / ngoặc đơn là trích nguyên văn, tên tiếng Anh: không tính
    noname = re.sub(r"\b[A-Z][\w'’]*(?: (?:the|and|with|from|for|of|that|this|their) [A-Z][\w'’]*)+", " ", plain_out)  # "Just the Links"
    left = sorted(set(_EN_LEFT_RE.findall(re.sub(r"[\"“”«»「『(（][^\"“”«»」』)）]*[\"“”«»」』)）]", " ", noname))) & set(re.findall(r"[a-z]+", plain_in)))
    if left:
        return "còn từ tiếng Anh chưa dịch: " + ", ".join(left[:5]) + " (dịch hết các từ này)"
    return ""


def _added_text(src: str, out: str, lang: str, from_: str = "vi") -> str | None:
    """Dấu hiệu bản dịch không giống bản gốc (thêm, bớt, đổi tên, trả lời thay vì dịch…): lý do, hoặc None."""
    urls = set(URL_RE.findall(out)) - set(URL_RE.findall(src))
    if urls:
        return "bản dịch có đường link không có trong bản gốc: không thêm link/nguồn"
    if LEAK_RE.search(out) and not re.search(_EN_LEAK_OK_RE if from_ == "en" else LEAK_OK_RE, src):
        return "bản dịch lẫn chữ của lời nhắc / nói về việc dịch: chỉ trả bản dịch của bản gốc"
    # Model dịch luôn lời báo lỗi của lần thử lại ("thẻ lệch: thiếu ['%s'] thừa []" -> "カードの不整合：不足 ['%s'] 過剰 []",
    # "Sorun: etiket hatası: eksik ['%s'] fazla []"): dạng danh sách ['…'] / [] không có trong bản gốc (18/12, 3 chuỗi lên site)
    if LIST_ECHO_RE.search(out) and not LIST_ECHO_RE.search(src):
        return "bản dịch lẫn chữ của lời nhắc / nói về việc dịch: chỉ trả bản dịch của bản gốc"
    src_digits = re.sub(r"(?<=\d)[.,\s](?=\d{3}\b)", "", src)  # 1.900 / 1,900 -> 1900
    extra_years = sorted(set(YEAR_RE.findall(out)) - set(re.findall(r"(?:19|20)\d\d", src_digits)))
    if extra_years:
        return "bản dịch có năm không có trong bản gốc (" + ", ".join(extra_years) + "): không thêm năm/ngày"
    s = src.strip()
    if (len(s) <= 120 and re.search(r"[?？]\s*$", s) and not re.search(r"[?？]", out)
            and not Q_END_RE.search(out.strip()) and not TOPIC_END_RE.search(out.strip())):
        return "bản gốc là câu hỏi: chỉ dịch câu hỏi, không trả lời"
    # Lặp một cụm dài nhiều lần (model bị lặp vòng)
    m = re.search(r"(.{12,}?)(?:\s*\1){2,}", out, re.S)
    if m and not re.search(re.escape(m.group(1)) + r"\s*" + re.escape(m.group(1)), src):
        return "bản dịch lặp lại cùng một cụm nhiều lần"
    flat = re.sub(r"[\s-]", "", out).lower()
    # Giữ nguyên, hoặc phần tên được phiên âm nhưng phần số + chữ đi liền vẫn đúng (Bitcoin2X -> 비트코인2X)
    digits = re.sub(r"\D", "", out)
    codes = list(dict.fromkeys(CODE_RE.findall(re.sub(r"%\d*\$?[sdf]|\{[a-z_]+\}", " ", src))))
    if from_ == "en":
        codes = [c for c in codes if not _EN_SOFT_CODE_RE.match(c)]
    lost = [c for c in codes if not UNIT_RE.match(c) and re.sub(r"-", "", c).lower() not in flat
            and not all(part.lower() in flat for part in re.findall(r"\d+(?:[.,]\d+)*[A-Za-z]*", c))]
    # số kèm đơn vị: đơn vị được dịch, nhưng con số phải còn (6.000MW -> 6 000 МВт)
    lost += [c for c in codes if UNIT_RE.match(c) and len(re.sub(r"\D", "", c)) >= 3 and re.sub(r"\D", "", c) not in digits]
    if lost:
        return "bản dịch làm mất / đổi mã hoặc tên có số: " + ", ".join(lost[:5]) + " (phải giữ nguyên)"
    a, b = _size(src), _size(out)
    r = LEN_RATIO.get(lang, 1.0) / (0.84 if from_ == "en" else 1.0)  # tỷ lệ đo trên bản gốc tiếng Việt; tiếng Anh ít chữ hơn
    if a >= 15 and b < 0.35 * r * a:
        return "bản dịch ngắn hơn nhiều so với bản gốc: có thể bỏ sót nội dung"
    if a >= 6 and b > 2.8 * r * a + 8:
        return "bản dịch dài hơn nhiều so với bản gốc: có thể thêm nội dung"
    if lang == "ja" and len(HAN_RE.findall(out)) >= 40 and not KANA_RE.search(out):
        return "bản tiếng Nhật không có kana: có thể đã dịch sang tiếng Trung"
    return None


# ---------------------------------------------------------------- ràng buộc trung thành (dịch từ tiếng Việt)
# 1) Khoá: ngày, giờ, mã có số, tên riêng được thay bằng thẻ giữ chỗ trước khi gửi model và điền lại bằng code
#    (model không thể đổi số ngày, thêm năm, đổi tên công ty). 2) Câu: gửi mảng câu đánh số, model phải trả đúng
#    số câu (không thêm / bớt / gộp câu, không trả lời thay vì dịch). 3) Nhiệt độ thấp, seed cố định.
SEED = 42
# Lượt thử lại của cùng một việc (worker.py đặt theo số lần việc đó đã hỏng trên máy này). Lượt sau đổi seed và nhiệt độ
# ngay từ lần đầu: trước đây mọi lượt cùng seed, nhiệt độ 0 -> 4 lượt cho đúng một bản dịch sai (17/12)
RETRY_ROUND = 0
LOCK_ID0 = 900  # id thẻ khoá (thẻ thật của bài < 900)
CURRENCY = {"USD", "VND", "EUR", "JPY", "CNY", "KRW", "GBP", "USDT", "USDC"}
_ENT: dict | None = None


def _entities() -> dict:
    global _ENT
    if _ENT is None:
        import os
        try:
            with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "entities.json"), encoding="utf-8") as f:
                _ENT = {k: v for k, v in json.load(f).items() if not k.startswith("_") and isinstance(v, dict)}
        except (OSError, ValueError):
            _ENT = {}
        # Tên bản địa chuẩn từ máy chủ (local_names.json, worker tải từ /local-names: danh sách đã duyệt ở trang
        # "Tên bản địa" + tên bản địa trong ô keyword liên kết nội bộ): nguồn gốc, đè lên entities.json
        try:
            with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "local_names.json"), encoding="utf-8") as f:
                for n, loc in (json.load(f).get("names") or {}).items():
                    if isinstance(n, str) and n.strip() and isinstance(loc, dict):
                        _ENT[n] = {**_ENT.get(n, {}), **{k: v for k, v in loc.items() if isinstance(v, str) and v.strip()}}
        except (OSError, ValueError, AttributeError):
            pass
        # Tên coin, token, sàn (names.json): giữ nguyên chữ gốc ở mọi ngôn ngữ, như mục rỗng {} của entities.json
        try:
            with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "names.json"), encoding="utf-8") as f:
                for n in json.load(f).get("names", []):
                    if isinstance(n, str) and n.strip() and n not in _ENT:
                        _ENT[n] = {}
        except (OSError, ValueError, AttributeError):
            pass
    return _ENT


MONTHS = {
    "en": ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"],
    "es": ["enero", "febrero", "marzo", "abril", "mayo", "junio", "julio", "agosto", "septiembre", "octubre", "noviembre", "diciembre"],
    "pt": ["janeiro", "fevereiro", "março", "abril", "maio", "junho", "julho", "agosto", "setembro", "outubro", "novembro", "dezembro"],
    "fr": ["janvier", "février", "mars", "avril", "mai", "juin", "juillet", "août", "septembre", "octobre", "novembre", "décembre"],
    "de": ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"],
    "tr": ["Ocak", "Şubat", "Mart", "Nisan", "Mayıs", "Haziran", "Temmuz", "Ağustos", "Eylül", "Ekim", "Kasım", "Aralık"],
    "ru": ["января", "февраля", "марта", "апреля", "мая", "июня", "июля", "августа", "сентября", "октября", "ноября", "декабря"],
    "ru_n": ["январь", "февраль", "март", "апрель", "май", "июнь", "июль", "август", "сентябрь", "октябрь", "ноябрь", "декабрь"],
}


def _fmt_date(d: int | None, m: int, y: int | None, lang: str) -> str:
    """Ngày theo cách viết của ngôn ngữ đích; d=None: tháng/năm."""
    if lang in ("zh", "zh-tw", "ja"):
        return (f"{y}年" if y else "") + f"{m}月" + (f"{d}日" if d else "")
    if lang == "ko":
        return " ".join(x for x in ((f"{y}년" if y else ""), f"{m}월", (f"{d}일" if d else "")) if x)
    if lang == "ru":
        if d is None:
            return f"{MONTHS['ru_n'][m - 1]} {y} г."
        return f"{d} {MONTHS['ru'][m - 1]}" + (f" {y} г." if y else "")
    mn = MONTHS.get(lang, MONTHS["en"])[m - 1]
    if lang == "en":
        return f"{mn} {y}" if d is None else f"{mn} {d}" + (f", {y}" if y else "")
    if lang in ("es", "pt"):
        return f"{mn} de {y}" if d is None else f"{d} de {mn}" + (f" de {y}" if y else "")
    if lang == "de":
        return f"{mn} {y}" if d is None else f"{d}. {mn}" + (f" {y}" if y else "")
    return f"{mn} {y}" if d is None else f"{d} {mn}" + (f" {y}" if y else "")  # fr, tr


def _fmt_month(m: int, lang: str) -> str:
    """Tên tháng (không kèm năm) theo ngôn ngữ đích. Kiểm tra (_must_ok) chấp nhận cả cách viết khác có đủ số tháng."""
    if lang in ("zh", "zh-tw", "ja"):
        return f"{m}月"
    if lang == "ko":
        return f"{m}월"
    if lang == "vi":
        return f"tháng {m}"
    if lang == "ru":
        return MONTHS["ru_n"][m - 1]
    return MONTHS.get(lang, MONTHS["en"])[m - 1]


def _fmt_quarter(q: int, y: int, lang: str) -> str:
    """Quý q năm y theo cách viết của ngôn ngữ đích. Kiểm tra (_must_ok) chấp nhận cả cách viết khác nếu đủ số quý và năm
    (Q4 2025 = fourth quarter of 2025; 第4季度 = 第四季度)."""
    o = lambda xs: xs[q - 1]
    return {
        "zh": f"{y}年第{o('一二三四')}季度", "zh-tw": f"{y}年第{o('一二三四')}季", "ja": f"{y}年第{q}四半期", "ko": f"{y}년 {q}분기",
        "en": f"{o(['first', 'second', 'third', 'fourth'])} quarter of {y}",
        "es": f"{o(['primer', 'segundo', 'tercer', 'cuarto'])} trimestre de {y}",
        "pt": f"{o(['primeiro', 'segundo', 'terceiro', 'quarto'])} trimestre de {y}",
        "fr": f"{o(['premier', 'deuxième', 'troisième', 'quatrième'])} trimestre {y}",
        "de": f"{q}. Quartal {y}", "ru": f"{q}-й квартал {y} г.", "tr": f"{y} yılının {q}. çeyreği", "vi": f"quý {q}/{y}",
    }.get(lang, f"Q{q} {y}")


_LOCK_RE: re.Pattern | None = None


def _lock_re() -> re.Pattern:
    """Regex khoá tên/ngày/giờ/mã (dựng một lần: danh sách tên có hơn 2.000 mục)."""
    global _LOCK_RE
    if _LOCK_RE is None:
        _LOCK_RE = _build_lock_re()
    return _LOCK_RE


def _build_lock_re() -> re.Pattern:
    names = sorted(_entities(), key=len, reverse=True)
    ent = "|".join(re.escape(n) for n in names) or r"(?!x)x"
    return re.compile(
        r"(?P<ent>(?<![\w.])(?:" + ent + r")(?![\w]))"
        r"|(?P<dmy>(?<![\d/.,])(?P<d1>\d{1,2})/(?P<m1>\d{1,2})/(?P<y1>(?:19|20)\d\d)(?![\d/]))"
        # quý N/năm (17/12: "quý 4/2025" bị đọc thành tháng 4/2025 -> dặn model viết "2025年4月", sai nghĩa)
        r"|(?P<qy>(?<!\w)(?i:quý)\s+(?P<q5>[1-4])/(?P<y5>(?:19|20)\d\d)(?![\d/]))"
        r"|(?P<my>(?:[Tt]háng\s+)?(?<![\d/.,])(?P<m2>\d{1,2})/(?P<y2>(?:19|20)\d\d)(?![\d/]))"
        # "tháng N" không kèm năm (17/12 #45200 tr: "Từ tháng 10" bị dịch thành "Ocak" = tháng 1). Sau nhóm my: "tháng 10/2025" vẫn
        # là tháng/năm. Không bắt "tháng 10 năm 2025" ở đây (năm kiểm tra riêng), không bắt "3 tháng" (khoảng thời gian)
        r"|(?P<mo>(?<!\w)[Tt]háng\s+(?P<m6>1[0-2]|[1-9])(?![\d/.,]\d|\d|/))"
        # ngày/tháng không có năm: chỉ khi đứng sau từ chỉ thời điểm (7/12 thành viên là phân số, không phải ngày)
        r"|(?P<dm>(?P<w3>(?<!\w)(?i:ngày|phiên|hôm|từ|đến|tới|trước|sau|đêm|sáng|trưa|chiều|tối|đầu|cuối|giữa|lúc|vào|hạn|chót|hết|kể từ)\s+)"
        r"(?P<d3>\d{1,2})/(?P<m3>\d{1,2})(?![\d/.,]\d|[\d/]))"
        r"|(?P<hm>(?<![\w:])(?P<h4>\d{1,2})h(?P<mi4>\d{2})?(?!\w)(?=\s+(?P<ap4>sáng|trưa|chiều|tối|đêm)(?!\w))?)"
        r"|(?P<code>(?<![\w.-])(?=[A-Za-z0-9.\-]*[A-Za-z])(?=[A-Za-z0-9.\-]*\d)[A-Za-z0-9][A-Za-z0-9.\-]*[A-Za-z0-9](?![\w-]))"
        r"|(?P<dot>(?<![\w.])[A-Za-z][A-Za-z0-9]*\.(?:ai|AI|com|io|xyz|org|net|finance|exchange|fun)(?![\w.]))"
        r"|(?P<mixed>(?<![\w.])[A-Z][a-z]+(?:[A-Z][A-Za-z]*)+(?![\w])|(?<![\w.])[A-Z]{2,}[a-z]+[A-Za-z]*(?![\w]))"
        r"|(?P<caps>(?<![\w.])[A-Z]{2,6}(?![\w]))"
    )


def _musts(text: str, lang: str, src: str = "vi") -> list[tuple[str, str]]:
    """Cụm bắt buộc có trong bản dịch: [(chữ trong bản gốc, cách viết đúng ở ngôn ngữ đích)] cho ngày, giờ, tên riêng,
    mã có số, tên thương hiệu viết hoa giữa chừng (SpaceX) hay có đuôi tên miền (Robotec.ai). Không đổi chữ gửi cho model:
    model được dặn viết đúng các cụm này và code kiểm tra lại (thiếu / viết khác -> dịch lại)."""
    out: list[tuple[str, str]] = []
    rx = _lock_re()
    ents = _entities()

    def sub(m: re.Match) -> str:
        g, w = m.lastgroup, m.group(0)
        want = None
        if src == "en" and (g in ("dmy", "qy", "mo", "my", "dm", "hm") or (g == "ent" and not _en_name_ok(w))
                            or (g == "code" and _EN_SOFT_CODE_RE.match(w)) or (g == "mixed" and re.match(r"^[A-Z]{2,}s$", w))):
            return w  # khuôn ngày/giờ là của tiếng Việt; tên trùng từ thường, "Q4", "ETFs": dịch bình thường
        if g == "ent":
            want = ents.get(w, {}).get(lang) or LOCAL_NAMES.get(w, {}).get(lang) or w
        elif g == "dmy":
            d, mo, y = int(m["d1"]), int(m["m1"]), int(m["y1"])
            want = _fmt_date(d, mo, y, lang) if 1 <= d <= 31 and 1 <= mo <= 12 else None
        elif g == "qy":
            want = _fmt_quarter(int(m["q5"]), int(m["y5"]), lang)
        elif g == "mo":
            want = _fmt_month(int(m["m6"]), lang)
        elif g == "my":
            mo, y = int(m["m2"]), int(m["y2"])
            want = _fmt_date(None, mo, y, lang) if 1 <= mo <= 12 else None
        elif g == "dm":
            d, mo = int(m["d3"]), int(m["m3"])
            want = _fmt_date(d, mo, None, lang) if 1 <= d <= 31 and 1 <= mo <= 12 else None
            w = w[len(m["w3"]):]
        elif g == "hm":
            h, mi = int(m["h4"]), m["mi4"] or "00"
            if m["ap4"] in ("chiều", "tối") and h < 12 or m["ap4"] == "đêm" and 6 <= h < 12:
                h += 12
            want = f"{h}:{mi}" if h <= 24 else None
        elif g == "code":
            want = None if UNIT_RE.match(w) else w
        elif g in ("dot", "mixed"):
            want = w
        # caps (BTC, CEO, ETF…): không bắt buộc (CEO, ETF được dịch ở một số ngôn ngữ)
        if want and (w, want) not in out:
            out.append((w, want))
        return w

    for part in re.split(r"(</?g\d+>|<x\d+/>)", text)[::2]:
        rx.sub(sub, part)
    return out


def _soft_names(text: str, lang: str) -> list[tuple[str, str]]:
    """Tên lạ (chưa có trong danh sách tên) ở tiếng Trung/Nhật/Hàn/Nga: dặn model giữ chữ Latin và tự sửa nếu bị phiên âm,
    nhưng KHÔNG đánh hỏng bản dịch vì chúng (16/12: bắt buộc cứng làm ~35 bài thất bại: tên ghép nhầm "Louis Alberto
    Musalem", địa danh "Brazos County", cụm từ thường "Digital Assets"; thử lại thì sửa tên này rơi tên khác)."""
    if lang not in KEEP_LATIN_LANGS:
        return []
    return [(n, n) for n in _unknown_names(TAG_RE.sub(" ", text))]


def _norm(s: str) -> str:
    return re.sub(r"[\s\u00a0.,]", "", s).lower()


_DATE_SRC_RE = re.compile(r"\d+/\d+|tháng|\d+h\d*", re.I)


# Tên bản địa thông dụng: bản dịch viết theo kiểu bản địa (以太坊, 비트코인, エヌビディア) hay giữ chữ gốc đều đúng.
# Trước đây chỉ chấp nhận đúng một cách viết -> bản dịch tốt bị trả lại 4 lần rồi thất bại (14/12: ~60% lỗi của máy local).
_COMMON_ALIASES = {
    "Bitcoin": {"zh": ["比特币"], "zh-tw": ["比特幣"], "ja": ["ビットコイン"], "ko": ["비트코인"], "ru": ["биткоин", "биткойн"]},
    "Ethereum": {"zh": ["以太坊", "以太币"], "zh-tw": ["以太坊", "以太幣"], "ja": ["イーサリアム"], "ko": ["이더리움"], "ru": ["эфириум", "эфир"]},
    "Ether": {"zh": ["以太币"], "zh-tw": ["以太幣"], "ja": ["イーサ"], "ko": ["이더"], "ru": ["эфир"]},
    "Solana": {"zh": ["索拉纳"], "zh-tw": ["索拉納"], "ja": ["ソラナ"], "ko": ["솔라나"], "ru": ["солана"]},
    "Tether": {"zh": ["泰达币", "泰达"], "zh-tw": ["泰達幣", "泰達"], "ja": ["テザー"], "ko": ["테더"]},
    "Ripple": {"zh": ["瑞波"], "zh-tw": ["瑞波"], "ja": ["リップル"], "ko": ["리플"], "ru": ["рипл"]},
    "Dogecoin": {"zh": ["狗狗币"], "zh-tw": ["狗狗幣"], "ja": ["ドージコイン"], "ko": ["도지코인"], "ru": ["догикоин", "доджкоин"]},
    "Cardano": {"zh": ["卡尔达诺"], "zh-tw": ["卡爾達諾"], "ja": ["カルダノ"], "ko": ["카르다노"], "ru": ["кардано"]},
    "Binance": {"zh": ["币安"], "zh-tw": ["幣安"], "ja": ["バイナンス"], "ko": ["바이낸스"], "ru": ["бинанс"]},
    "Coinbase": {"ja": ["コインベース"], "ko": ["코인베이스"]},
    "Nvidia": {"zh": ["英伟达", "辉达"], "zh-tw": ["輝達", "英偉達"], "ja": ["エヌビディア"], "ko": ["엔비디아"], "ru": ["нвидиа"]},
    "BlackRock": {"zh": ["贝莱德"], "zh-tw": ["貝萊德"], "ja": ["ブラックロック"], "ko": ["블랙록"], "ru": ["блэкрок"]},
    "Tesla": {"zh": ["特斯拉"], "zh-tw": ["特斯拉"], "ja": ["テスラ"], "ko": ["테슬라"], "ru": ["тесла"]},
    "Microsoft": {"zh": ["微软"], "zh-tw": ["微軟"], "ja": ["マイクロソフト"], "ko": ["마이크로소프트"], "ru": ["майкрософт"]},
    "Google": {"zh": ["谷歌"], "zh-tw": ["谷歌", "Google"], "ja": ["グーグル"], "ko": ["구글"], "ru": ["гугл"]},
    "Apple": {"zh": ["苹果"], "zh-tw": ["蘋果"], "ja": ["アップル"], "ko": ["애플"], "ru": ["эппл"]},
    "Amazon": {"zh": ["亚马逊"], "zh-tw": ["亞馬遜"], "ja": ["アマゾン"], "ko": ["아마존"], "ru": ["амазон"]},
    "AMD": {"zh": ["超威", "超微"], "zh-tw": ["超微"]},
    "OpenAI": {"*": ["Open AI"]},
    "Meta": {"zh": ["脸书"], "zh-tw": ["臉書"], "ja": ["メタ"], "ko": ["메타"], "ru": ["мета"]},
    "Intel": {"zh": ["英特尔"], "zh-tw": ["英特爾"], "ja": ["インテル"], "ko": ["인텔"], "ru": ["интел"]},
    "Samsung": {"zh": ["三星"], "zh-tw": ["三星"], "ja": ["サムスン"], "ko": ["삼성"], "ru": ["самсунг"]},
    "Circle": {"ja": ["サークル"], "ko": ["서클"]},
    "Ripple Labs": {"ja": ["リップル"], "ko": ["리플"]},
    "Robinhood": {"ja": ["ロビンフッド"], "ko": ["로빈후드"]},
    "Grayscale": {"zh": ["灰度"], "zh-tw": ["灰階"], "ja": ["グレースケール"], "ko": ["그레이스케일"]},
    "Fidelity": {"zh": ["富达"], "zh-tw": ["富達"], "ja": ["フィデリティ"], "ko": ["피델리티"]},
    "Strategy": {"ja": ["ストラテジー"], "ko": ["스트래티지"], "ru": ["стратеджи"]},
    # Fed: tên cơ quan thường được dịch (ФРС, Reserva Federal…); 15/12 bản tiếng Nga đúng mà bị trả lại 4 lần
    "Fed": {"zh": ["美联储", "联储"], "zh-tw": ["聯準會", "聯儲"], "ja": ["FRB", "連邦準備制度"], "ko": ["연준", "연방준비제도"],
            "ru": ["ФРС"], "es": ["Reserva Federal"], "pt": ["Federal Reserve", "Reserva Federal"], "fr": ["Réserve fédérale"],
            "de": ["Notenbank", "Federal Reserve", "US-Notenbank"], "tr": ["Federal Rezerv"], "*": ["Federal Reserve"]},
}


# Tên bản địa CHUẨN của coin / sàn lớn (báo crypto bản địa dùng: CoinPost, 블록미디어, 金色财经, 動區動趨, ForkLog).
# Có trong bảng: dặn model viết tên này; kiểm tra chấp nhận tên này hoặc chữ gốc, cách viết khác là sai.
# Không có trong bảng (hàng nghìn token nhỏ của names.json): giữ chữ gốc, vì không kiểm chứng được tên bản địa.
# Chỉ đưa vào tên chắc chắn chuẩn; tiếng Latin (en/es/pt/fr/de/tr) giữ nguyên chữ gốc.
LOCAL_NAMES = {
    "Bitcoin": {"zh": "比特币", "zh-tw": "比特幣", "ja": "ビットコイン", "ko": "비트코인", "ru": "биткоин"},
    "Ethereum": {"zh": "以太坊", "zh-tw": "以太坊", "ja": "イーサリアム", "ko": "이더리움"},
    "Solana": {"ja": "ソラナ", "ko": "솔라나"},
    "Tether": {"zh": "泰达币", "zh-tw": "泰達幣", "ja": "テザー", "ko": "테더"},
    "Ripple": {"zh": "瑞波", "zh-tw": "瑞波", "ja": "リップル", "ko": "리플"},
    "Dogecoin": {"zh": "狗狗币", "zh-tw": "狗狗幣", "ja": "ドージコイン", "ko": "도지코인"},
    "Cardano": {"ja": "カルダノ", "ko": "카르다노"},
    "Binance": {"zh": "币安", "zh-tw": "幣安", "ja": "バイナンス", "ko": "바이낸스"},
    "Coinbase": {"ja": "コインベース", "ko": "코인베이스"},
    "Upbit": {"ko": "업비트"},
    "Bithumb": {"ko": "빗썸"},
}


_TICKERS = {"Bitcoin": ["BTC"], "Ethereum": ["ETH"], "Ether": ["ETH"], "Solana": ["SOL"], "Tether": ["USDT"], "Ripple": ["XRP"],
            "Dogecoin": ["DOGE"], "Cardano": ["ADA"], "Toncoin": ["TON"], "Litecoin": ["LTC"], "Avalanche": ["AVAX"]}


def _alias_ok(src_part: str, want: str, out: str, lang: str) -> bool:
    """Tên riêng: chấp nhận chữ gốc (Nvidia), cách viết bắt buộc, hoặc tên bản địa thông dụng / tên ở ngôn ngữ khác
    trong entities.json. Tiếng Nga: so theo gốc từ (Биткоин -> биткоина, Сэйлор -> Сэйлора)."""
    if _has_vietnamese(src_part) or re.search(r"\d", src_part):  # chỉ áp cho tên riêng, không cho ngày tháng / cụm tiếng Việt
        return False
    low = out.lower()
    cands = {src_part, want}
    cands |= set(_COMMON_ALIASES.get(src_part, {}).get(lang, [])) | set(_COMMON_ALIASES.get(src_part, {}).get("*", []))
    cands |= {LOCAL_NAMES.get(src_part, {}).get(lang, "")}
    cands |= set(_TICKERS.get(src_part, []))  # "Strive mua Bitcoin thêm 99 BTC" -> "achète 99 BTC": mã coin thay tên là đúng
    ent = (_entities() or {}).get(src_part) or {}
    if isinstance(ent.get(lang), str):
        cands.add(ent[lang])
    for c in cands:
        c = (c or "").strip()
        if not c:
            continue
        if _norm(c) in _norm(out):
            return True
        if lang == "ru" and re.search(r"[а-яё]", c, re.I):  # biến cách: so 5 chữ đầu của mỗi từ
            stems = [w[:max(4, len(w) - 2)].lower() for w in re.findall(r"[а-яё]{3,}", c, re.I)]
            if stems and all(st in low for st in stems):
                return True
    return False


def _must_ok(src_part: str, want: str, out: str, lang: str = "") -> bool:
    """Cụm bắt buộc có trong bản dịch. Ngày/giờ: đủ các số (ngày, năm…); tháng viết bằng chữ được chấp nhận theo gốc từ
    của tên tháng trong cách viết chuẩn ("январь" -> "в январе", "2026년 3월" -> "2026년 3월에").
    Tên riêng: chữ gốc hoặc tên bản địa thông dụng đều đúng (_alias_ok)."""
    if _norm(want) in _norm(out):
        return True
    if lang and _alias_ok(src_part, want, out, lang):
        return True
    nums = re.findall(r"\d+", src_part)
    if not nums or not _DATE_SRC_RE.search(src_part):
        return False
    # Quý: phải có chữ "quý" của ngôn ngữ đích, không thì "2025年4月" (tháng 4) cũng lọt vì đủ số
    if re.match(r"(?i)quý\b", src_part) and not re.search(r"季|四半期|분기|quarter|\bQ[1-4]\b|trimest|quartal|квартал|çeyre", out, re.I):
        return False
    low = out.lower()
    stems = [w[:4].lower() for w in re.findall(r"[^\W\d_]{3,}", want)]
    month_word = any(st in low for st in stems)
    for n in nums:
        if re.search(rf"(?<!\d)0*{int(n)}(?!\d)", out):
            continue
        if month_word and int(n) <= 12:
            continue
        return False
    return True


_ABBR_RE = re.compile(r"(?:\b(?:TP|Mr|Ms|Mrs|Dr|St|Inc|Corp|Ltd|Co|vs|No|Jr|Sr|U\.S|e\.g|i\.e|v\.v|Jan|Feb|Aug|Sept|Oct|Nov|Dec|Gov|Sen|Rep|Gen|Prof|approx|est|a\.m|p\.m)|(?<![\w])[A-Z])\.$")
# "1." đứng riêng (số thứ tự đầu mục). Trước đây mọi "số." cuối câu đều bị coi là số thứ tự nên "…công bố đầu tháng 10. Trong đó…"
# không được tách câu: model dịch gộp hai câu và làm rơi tên (17/12 #168902 ko: mất "CFTC" cả sau khi khoá tên)
_ORD_RE = re.compile(r"^\d{1,2}\.$")


def _sentences(text: str) -> list[str]:
    """Tách đoạn (đã khoá) thành câu; không tách trong cặp thẻ <gN>…</gN>, sau chữ viết tắt hay khi câu sau viết thường."""
    out, start = [], 0
    for m in re.finditer(r"[.!?…。！？]+[\"'”’)\]]*(?:</g\d+>)*(\s+)(?=\S)", text):
        piece = text[start:m.start(1)]
        nxt = text[m.end(1):m.end(1) + 1]
        if _open_pairs(piece) or _ABBR_RE.search(TAG_RE.sub("", piece).rstrip("\"'”’)]")) or _ORD_RE.match(TAG_RE.sub("", piece).strip()) or nxt.islower():
            continue
        out.append(piece.strip())
        start = m.end(1)
    out.append(text[start:].strip())
    return [x for x in out if x]


def _join(sents: list[str], lang: str) -> str:
    return ("" if lang in ("zh", "zh-tw", "ja") else " ").join(x.strip() for x in sents)


# Chữ viết theo ngôn ngữ, giống kiểm tra tự động của máy chủ (multilang/includes/qa.php, DB_ML_QA::check): kiểm tra
# ngay từng đoạn để chỉ dịch lại đoạn sai, thay vì máy chủ trả cả bài về (15/12: 159 lần trong 2 ngày, phần lớn vì
# lẫn chữ Hán trong bản tiếng Thổ/Pháp/Nga, đoạn zh-tw không có chữ Hán, gộp dòng làm lệch số khối chữ).
_HAN = "\u3400-\u4dbf\u4e00-\u9fff"
_KANA = "\u3040-\u30ff"
_KANA_ZH = "\u3040-\u30fa\u30fc-\u30ff"  # trừ ・ (tiếng Trung hay dùng giữa tên)
_HANGUL = "\u1100-\u11ff\uac00-\ud7af"
_CYR = "\u0400-\u04ff"
_LATIN_BAD = {"chữ Hán": _HAN, "chữ kana": _KANA, "chữ Hàn": _HANGUL, "chữ Kirin": _CYR}
_SCRIPT_BAD = {
    "en": {"chữ Hán": _HAN, "chữ kana": _KANA, "chữ Hàn": _HANGUL},
    "zh": {"chữ kana (Nhật)": _KANA_ZH, "chữ Hàn": _HANGUL}, "zh-tw": {"chữ kana (Nhật)": _KANA_ZH, "chữ Hàn": _HANGUL},
    "ja": {"chữ Hàn": _HANGUL}, "ko": {"chữ kana (Nhật)": _KANA},
    "ru": {"chữ Hán": _HAN, "chữ kana": _KANA, "chữ Hàn": _HANGUL},
    "es": _LATIN_BAD, "pt": _LATIN_BAD, "tr": _LATIN_BAD, "de": _LATIN_BAD, "fr": _LATIN_BAD,
}
_SCRIPT_NEED = {"zh": _HAN, "zh-tw": _HAN, "ja": _HAN + _KANA, "ko": _HANGUL, "ru": _CYR}


def _script_issue(plain_in: str, plain_out: str, lang: str, src: str = "vi") -> str:
    """Lỗi chữ viết của một đoạn: lẫn chữ viết của ngôn ngữ khác (không có sẵn trong bản gốc), hoặc bản tiếng
    Trung/Nhật/Hàn/Nga không có chữ của ngôn ngữ đó (chưa dịch / dịch nhầm ngôn ngữ). Rỗng = không lỗi."""
    name = LANG_NAMES.get(lang, lang)
    for label, rng in _SCRIPT_BAD.get(lang, {}).items():
        bad = [c for c in dict.fromkeys(re.findall(f"[{rng}]", plain_out)) if c not in plain_in]
        if bad:
            return f"bản dịch lẫn {label}: {''.join(bad[:12])} (viết toàn bộ bằng {name}, không để sót chữ đó)"
    need = _SCRIPT_NEED.get(lang)
    if need and len(plain_out) > 12 and (_low_words(plain_in) >= 4 if src == "en" else sum(_has_vietnamese(w) for w in plain_in.split()) >= 2) \
            and not re.search(f"[{need}]", plain_out):
        return f"bản dịch không có chữ {name}: phải dịch sang {name}"
    return ""


def _lines_issue(text: str, out: str) -> str:
    """Đoạn nhiều dòng: bản dịch phải giữ đúng số dòng có chữ (máy chủ đếm mỗi dòng là một khối, gộp dòng -> trả cả bài)."""
    if "\n" not in text.strip():
        return ""
    count = lambda s: sum(1 for ln in s.split("\n") if TAG_RE.sub("", ln).strip())  # noqa: E731
    a, b = count(text), count(out)
    if a != b:
        return f"bản gốc có {a} dòng nhưng bản dịch có {b} dòng: giữ đúng từng dòng, không gộp hay tách dòng"
    return ""


# Tên riêng chữ Latin (2-4 chữ viết hoa: "Mike Wilson", "Morgan Stanley") gặp trong bản gốc tiếng Việt mà chưa có trong
# danh sách tên: worker gửi về máy chủ (/names-seen) để tra Wikipedia và chờ người duyệt tên bản địa.
SEEN: dict = {}
_SEEN_RE = re.compile(r"(?<![\w.])[A-Z][A-Za-z'’&-]*[a-z][A-Za-z'’&-]*(?:\s+(?:of\s+|de\s+|van\s+|von\s+)?[A-Z][A-Za-z'’&-]*[a-z][A-Za-z'’&-]*){1,3}(?![\w])")
_SEEN_HEAD = {"Theo", "Khi", "Trong", "Sau", "Hai", "Con", "Tuy", "Tin", "Chi", "Kinh", "Giao", "Thay", "Ngay", "Nhu", "Danh",
              "Quy", "Anh", "Thanh", "Nam", "Ba", "Mua", "Xem", "Quan", "Loan", "Nga", "Khung", "Doanh", "Ngoai", "Tai", "Tren",
              "The", "This", "That", "In", "On", "At", "For", "And", "But", "If", "As", "Chairman", "President", "Chief", "Mr", "Ms"}


# Đuôi địa danh / cơ sở: có tên gọi theo ngôn ngữ đích (Brazos County -> 브라조스 카운티), không phải tên giữ chữ Latin
_PLACE_TAIL = {"County", "City", "State", "Province", "District", "Island", "Islands", "Valley", "Bay", "Beach", "Street",
               "Avenue", "Park", "River", "Lake", "Mountain", "Mountains", "Square", "Bridge", "Airport", "Harbor", "Coast"}


def _unknown_names(plain: str) -> list[str]:
    """Tên riêng chữ Latin nhiều chữ trong bản gốc chưa có trong danh sách tên (entities.json, local_names.json,
    names.json). Phần đã là tên biết / mã / tên thương hiệu (khớp regex khoá) được bỏ trước: "Nvidia Jensen Huang" không
    thành một tên lạ."""
    known = _entities()
    rx = _lock_re()
    blanked = rx.sub(lambda m: " | " if m.lastgroup in ("ent", "code", "mixed", "dot", "caps") else m.group(0), plain)
    out = []
    for m in _SEEN_RE.finditer(blanked):
        words = m.group(0).split()
        # "St. Louis Alberto Musalem": chữ sau St./Mt./Ft. là địa danh, không thuộc tên người phía sau
        if re.search(r"\b(?:St|Mt|Ft|Mount)\.?\s*$", blanked[:m.start()]):
            words.pop(0)
        while words and words[0] in _SEEN_HEAD:
            words.pop(0)
        if len(words) < 2 or _has_vietnamese(" ".join(words)) or words[-1] in _PLACE_TAIL:
            continue
        n = " ".join(words)
        if n not in known and n not in out:
            out.append(n)
    return out


def _collect_names(plain: str) -> None:
    if len(SEEN) > 2000:
        return
    for n in _unknown_names(plain):
        SEEN[n] = SEEN.get(n, 0) + 1


# Ngôn ngữ chữ không phải Latin: tên riêng chưa duyệt phải giữ nguyên chữ gốc (model hay tự phiên âm, không kiểm chứng
# được đúng sai: "Mike Wilson" -> 迈克·威尔逊). Tên đã duyệt ở trang "Tên bản địa" thì viết theo tên bản địa đã duyệt.
KEEP_LATIN_LANGS = {"zh", "zh-tw", "ja", "ko", "ru"}


_MAP_SCHEMA = {"type": "object", "properties": {"map": {"type": "array", "items": {"type": "object", "properties": {
    "name": {"type": "string"}, "written": {"type": "string"}}, "required": ["name", "written"]}}}, "required": ["map"]}


def _fix_renderings(out: str, names: list[tuple[str, str]], lang: str) -> str:
    """Tên trong bản dịch bị viết khác cách bắt buộc (tự phiên âm tên chưa duyệt: "マイク・ウィルソン" thay vì "Mike Wilson"):
    hỏi model chuỗi nào trong bản dịch là tên đó rồi thay bằng cách viết bắt buộc. Giữ nguyên câu (khoá tên bằng thẻ làm
    model mất nghĩa, thử 15/12). Chuỗi không có nguyên văn trong bản dịch / quá dài / chứa tên khác: bỏ qua."""
    plain = TAG_RE.sub("", out)
    user = json.dumps({"translation": plain, "names": [a_ for a_, _ in names]}, ensure_ascii=False)
    sysmsg = ("For each name in \"names\", find how it is written in the translation (any transliteration, translation or "
              "inflected form, e.g. Mike Wilson -> マイク・ウィルソン, Майка Уилсона). Copy that exact substring of the translation "
              "into \"written\" (without honorifics or particles like 氏, 씨, 先生). If the name does not appear, use \"\". "
              "Reply JSON {\"map\": [{\"name\": ..., \"written\": ...}]}.")
    try:
        raw = _chat([{"role": "system", "content": sysmsg}, {"role": "user", "content": user}], temperature=0.0,
                    fmt=_MAP_SCHEMA, max_out=600, seed=SEED)
        items = json.loads(raw).get("map") or []
    except Exception:  # noqa: BLE001
        return out
    want = dict(names)
    for it in items:
        if not isinstance(it, dict):
            continue
        n, w = str(it.get("name") or ""), str(it.get("written") or "").strip()
        if n not in want or not w or w == want[n] or len(w) > 3 * len(n) + 10 or w not in out:
            continue
        if any(o != n and (o in w or (v and v in w)) for o, v in want.items()):
            continue
        out = out.replace(w, want[n])
    return out


_FIX_SCHEMA = {"type": "object", "properties": {"fix": {"type": "array", "items": {"type": "object", "properties": {
    "fragment": {"type": "string"}, "replacement": {"type": "string"}}, "required": ["fragment", "replacement"]}}},
    "required": ["fix"]}


def _foreign_frags(plain_in: str, plain_out: str, lang: str) -> list[str]:
    """Cụm trong bản dịch không thuộc ngôn ngữ đích: chữ Hán/kana/Hàn/Kirin không có trong bản gốc (lấy cả từ chứa nó)
    và chữ tiếng Việt còn sót (gộp các chữ liền nhau: "bị trừng phạt")."""
    frags: list[str] = []
    for rng in _SCRIPT_BAD.get(lang, {}).values():
        for f in re.findall(f"[{rng}]+(?:[\\s·・][{rng}]+)*", plain_out):
            if f and f not in plain_in and f not in frags:
                frags.append(f)
    if lang != "vi":
        names = {w for w in _WORD_RE.findall(plain_in) if w[:1].isupper()}
        left = [w for w in dict.fromkeys(_WORD_RE.findall(plain_out)) if w not in names and w.lower() not in _LOAN_WORDS
                and _has_vietnamese(w, lang)]
        if left:
            alt = "|".join(re.escape(w) for w in sorted(left, key=len, reverse=True))
            word = rf"(?<![^\W\d_])(?:{alt})(?![^\W\d_])"
            for m in re.finditer(rf"{word}(?:\s+{word})*", plain_out):
                if m.group(0) not in frags:
                    frags.append(m.group(0))
    return frags[:12]


def _fix_frags(out: str, frags: list[str], plain_in: str, lang: str) -> str:
    """Hỏi model cách viết đúng (bằng ngôn ngữ đích) của từng cụm sót rồi thay đúng chỗ trong bản dịch. Thay thế còn
    chữ sai / quá dài: bỏ qua cụm đó."""
    name = LANG_NAMES.get(lang, lang)
    sysmsg = (f"You fix a translation into {name}. The listed fragments of it are not {name}: words left in Vietnamese, "
              f"or written in another language or script by mistake. For each fragment, give the {name} text that should "
              f"replace it so the sentence means exactly what the source says (keep any attached particle or ending "
              f"correct). The replacement must be written only in {name}. "
              "Reply JSON {\"fix\": [{\"fragment\": ..., \"replacement\": ...}]}.")
    user = json.dumps({"source": plain_in, "translation": TAG_RE.sub("", out), "fragments": frags}, ensure_ascii=False)
    bad_rng = "".join(_SCRIPT_BAD.get(lang, {}).values())

    def good(f: str, r: str) -> bool:
        return bool(r) and r != f and len(r) <= 3 * len(f) + 40 and "<" not in r and not (
            bad_rng and re.search(f"[{bad_rng}]", r)) and not (lang != "vi" and _has_vietnamese(r, lang))

    fixes: dict = {}
    try:
        raw = _chat([{"role": "system", "content": sysmsg}, {"role": "user", "content": user}], temperature=0.0,
                    fmt=_FIX_SCHEMA, max_out=800, seed=SEED)
        for it in json.loads(raw).get("fix") or []:
            if isinstance(it, dict):
                f, r = str(it.get("fragment") or ""), str(it.get("replacement") or "").strip()
                if f in frags and good(f, r):
                    fixes[f] = r
    except Exception:  # noqa: BLE001
        pass
    # Model hay chép lại nguyên cụm sai khi nhìn cả câu (thử 16/12: "despite承诺" -> "despite承诺"): hỏi riêng từng cụm,
    # không kèm bản dịch, như một câu dịch ngắn
    for f in frags:
        if f in fixes:
            continue
        fl = ("Chinese" if re.search(f"[{_HAN}]", f) else "Japanese" if re.search(f"[{_KANA}]", f) else "Korean"
              if re.search(f"[{_HANGUL}]", f) else "Russian" if re.search(f"[{_CYR}]", f) else "Vietnamese")
        try:
            r = _chat([{"role": "system", "content": f"Translate the given {fl} words into {name}. Reply with only the "
                        f"{name} translation, nothing else."},
                       {"role": "user", "content": f}], temperature=0.0, max_out=80, seed=SEED).strip().strip("\"'“”")
        except Exception:  # noqa: BLE001
            continue
        if good(f, r) and "\n" not in r:
            fixes[f] = r
    for f, r in fixes.items():
        pre = r"(?<![^\W\d_])" if ord(f[0]) < 0x2000 else ""
        post = r"(?![^\W\d_])" if ord(f[-1]) < 0x2000 else ""
        if lang in ("zh", "zh-tw", "ja"):
            out = re.sub(pre + re.escape(f) + post, lambda _m: r, out)
            continue
        # chữ Hán dính liền chữ Latin ("despite承诺 not"): thêm khoảng trắng khi thay
        out = re.sub(r"(\w?)" + pre + re.escape(f) + post + r"(\w?)",
                     lambda m: m.group(1) + (" " if m.group(1) else "") + r + (" " if m.group(2) else "") + m.group(2), out)
    return out


# ---------------------------------------------------------------- Claude sửa đoạn lỗi + ghi nhớ cách sửa (18/12)
# Qwen dịch; đoạn nào Qwen thử hết lượt vẫn trượt kiểm tra thì gửi riêng đoạn đó cho Claude (FIX_CHAT, worker.py đặt khi có
# API key), bản của Claude cũng phải qua đủ kiểm tra. Từ bản hỏng của Qwen và bản đúng của Claude rút ra quy tắc sửa lưu vào
# bảng "fix" (cùng tệp SQLite với bộ nhớ đệm): tên bị viết sai (앤트로픽 -> Anthropic), cụm chữ lạ bị sót (不受证券… -> tiếng
# Anh). Mọi bản dịch sau của Qwen được áp các quy tắc này trước khi kiểm tra: lỗi cũ tự sửa, không cần gọi AI.
FIX_CHAT = None
FIX_STATS = {"claude": 0, "claude_fail": 0, "learned": 0, "applied": 0}
_FIX_ROWS: dict = {}
# Bảng "Lỗi đã học" dùng chung trên máy chủ (translate-workers/learned-fixes.php): worker.py tải về FIXES, gửi lên NEW_FIXES / HITS.
FIXES: dict = {}          # lang -> [(bad, good, kind)] của máy chủ
NEW_FIXES: list = []      # quy tắc mới học, chờ gửi lên: {lang, bad, good, kind}
HITS: dict = {}           # (lang, bad) -> số lần đã tự sửa, chờ gửi lên
FAILED_OUT: list = []     # bản sai của đoạn dịch hỏng hẳn trong việc hiện tại: {lang, src, out, error} (máy local gửi lên)
FAILSEGS: dict = {}       # bản sai máy local đã gửi cho việc đang làm (máy Haiku tải về): src -> {out, error}


def _fixdb():
    db = _cache()
    if db is None:
        return None
    try:
        db.execute("CREATE TABLE IF NOT EXISTS fix (lang TEXT NOT NULL, bad TEXT NOT NULL, good TEXT NOT NULL, kind TEXT NOT NULL, "
                   "n INTEGER NOT NULL DEFAULT 0, t INTEGER NOT NULL, PRIMARY KEY (lang, bad))")
    except Exception:  # noqa: BLE001
        return None
    return db


def _learn(lang: str, bad: str, good: str, kind: str) -> None:
    bad, good = bad.strip(), good.strip()
    if not bad or not good or bad == good or len(bad) < 2 or len(bad) > 120 or "<" in bad or "<" in good:
        return
    db = _fixdb()
    if db is None:
        return
    try:
        db.execute("INSERT OR REPLACE INTO fix (lang, bad, good, kind, n, t) VALUES (?, ?, ?, ?, "
                   "COALESCE((SELECT n FROM fix WHERE lang=? AND bad=?), 0), ?)", (lang, bad, good, kind, lang, bad, int(time.time())))
        db.commit()
        _FIX_ROWS.pop(lang, None)
        FIX_STATS["learned"] += 1
    except Exception:  # noqa: BLE001
        pass
    NEW_FIXES.append({"lang": lang, "bad": bad, "good": good, "kind": kind})


def _learned(lang: str) -> list:
    """Quy tắc của máy chủ (FIXES) + quy tắc học trên máy này (SQLite, phòng khi chưa gửi lên được)."""
    if lang not in _FIX_ROWS:
        db = _fixdb()
        try:
            local = db.execute("SELECT bad, good, kind FROM fix WHERE lang=?", (lang,)).fetchall() if db else []
        except Exception:  # noqa: BLE001
            local = []
        rows = {b: (b, g, k) for b, g, k in local}
        rows.update({b: (b, g, k) for b, g, k in FIXES.get(lang, [])})
        _FIX_ROWS[lang] = sorted(rows.values(), key=lambda x: -len(x[0]))
    return _FIX_ROWS[lang]


def set_fixes(rows: list) -> None:
    """worker.py gọi sau khi tải bảng quy tắc từ máy chủ: [{lang, bad, good, kind}]."""
    out: dict = {}
    for r in rows or []:
        if isinstance(r, dict) and r.get("lang") and r.get("bad") and r.get("good"):
            out.setdefault(r["lang"], []).append((str(r["bad"]), str(r["good"]), str(r.get("kind") or "")))
    FIXES.clear()
    FIXES.update(out)
    _FIX_ROWS.clear()


def _apply_learned(out: str, plain_in: str, lang: str) -> str:
    """Áp quy tắc đã học: cụm chữ lạ -> luôn thay; tên viết sai -> chỉ thay khi bản gốc có tên đó."""
    used = []
    for bad, good, kind in _learned(lang):
        if bad not in out or (kind == "name" and good not in plain_in):
            continue
        out = out.replace(bad, good)
        used.append(bad)
    if used:
        FIX_STATS["applied"] += len(used)
        for b in used:
            HITS[(lang, b)] = HITS.get((lang, b), 0) + 1
        db = _fixdb()
        try:
            db.executemany("UPDATE fix SET n=n+1 WHERE lang=? AND bad=?", [(lang, b) for b in used])
            db.commit()
        except Exception:  # noqa: BLE001
            pass
    return out


def _map_names(out: str, names: list, chat) -> dict:
    """{tên bắt buộc: chuỗi trong bản dịch đang viết tên đó} (để học cách viết sai)."""
    if not names:
        return {}
    sysmsg = ("For each name in \"names\", find how it is written in the translation (any transliteration, translation or "
              "inflected form). Copy that exact substring of the translation into \"written\" (without honorifics or particles). "
              "If the name does not appear, use \"\". Reply JSON {\"map\": [{\"name\": ..., \"written\": ...}]}.")
    try:
        raw = chat([{"role": "system", "content": sysmsg},
                    {"role": "user", "content": json.dumps({"translation": TAG_RE.sub("", out), "names": names}, ensure_ascii=False)}],
                   temperature=0.0, fmt=_MAP_SCHEMA, max_out=600)
        raw = re.sub(r"^```\w*\n?|```\s*$", "", raw.strip()).strip()
        return {str(i.get("name")): str(i.get("written") or "").strip() for i in json.loads(raw).get("map") or [] if isinstance(i, dict)}
    except Exception:  # noqa: BLE001
        return {}


def _map_frags(frags: list, plain_in: str, out: str, lang: str, chat) -> dict:
    """{cụm chữ lạ trong bản dịch của Qwen: cách viết đúng bằng ngôn ngữ đích} (Claude trả lời)."""
    if not frags:
        return {}
    name = LANG_NAMES.get(lang, lang)
    sysmsg = (f"The listed fragments of this {name} translation are not {name} (left in another language by mistake). For each "
              f"fragment give the {name} words that should replace it, meaning exactly what the source says. "
              "Reply JSON {\"fix\": [{\"fragment\": ..., \"replacement\": ...}]}.")
    try:
        raw = chat([{"role": "system", "content": sysmsg},
                    {"role": "user", "content": json.dumps({"source": plain_in, "translation": TAG_RE.sub("", out), "fragments": frags}, ensure_ascii=False)}],
                   temperature=0.0, fmt=_FIX_SCHEMA, max_out=800)
        raw = re.sub(r"^```\w*\n?|```\s*$", "", raw.strip()).strip()
        bad_rng = "".join(_SCRIPT_BAD.get(lang, {}).values())
        res = {}
        for i in json.loads(raw).get("fix") or []:
            if not isinstance(i, dict):
                continue
            f, r = str(i.get("fragment") or ""), str(i.get("replacement") or "").strip()
            if f in frags and r and r != f and not (bad_rng and re.search(f"[{bad_rng}]", r)) and not (lang != "vi" and _has_vietnamese(r, lang)):
                res[f] = r
        return res
    except Exception:  # noqa: BLE001
        return {}


def learn_from(text: str, lang: str, bad_out: str, good: str, chat) -> None:
    """So bản dịch sai (của Qwen) với bản đúng của đoạn `text` để rút quy tắc: tên viết sai, cụm chữ lạ bị sót."""
    if not bad_out or chat is None:
        return
    plain_in = TAG_RE.sub("", text).strip()
    bplain, gplain = TAG_RE.sub("", bad_out), TAG_RE.sub("", good)
    musts = _musts(text, lang, "en" if STRICT_EN and not _has_vietnamese(plain_in) else "vi")
    miss = [b_ for a_, b_ in musts if not _must_ok(a_, b_, bad_out, lang) and _must_ok(a_, b_, good, lang)
            and not re.search(r"\d", b_ if a_ != b_ else "")]
    for name_, written in _map_names(bad_out, miss, chat).items():
        if name_ in miss and written and written in bplain and written not in gplain:
            _learn(lang, written, name_, "name")
    frags = _foreign_frags(plain_in, bplain, lang)
    for f_, r_ in _map_frags(frags, plain_in, bad_out, lang, chat).items():
        if f_ not in gplain:
            _learn(lang, f_, r_, "frag")


def learn_from_failseg(text: str, lang: str, good: str) -> None:
    """Máy Haiku vừa dịch đúng một đoạn mà máy local đã dịch hỏng (FAILSEGS): học quy tắc từ hai bản."""
    seg = FAILSEGS.get(text)
    if not seg:
        return
    try:
        learn_from(text, lang, str(seg.get("out") or ""), good, FIX_CHAT or _chat)
    except Exception:  # noqa: BLE001 - học không được thì thôi, bản dịch vẫn dùng
        pass


_VERIFY_SCHEMA = {"type": "object", "properties": {"real": {"type": "boolean"}, "quote": {"type": "string"},
    "missing": {"type": "string"}, "why": {"type": "string"}}, "required": ["real", "quote", "missing", "why"]}


def verify_issues(items: list, lang: str, src: str = "vi") -> list:
    """Thẩm định từng lời chê của máy kiểm tra (19/12): hỏi riêng từng lời chê, bắt trích nguyên văn chỗ sai.
    items: [{n, src, out, problem, quote, fix, level}] -> [{n, real, quote, missing, why}]. Lời chê không phải của máy
    kiểm tra AI (level khác "ai") không thẩm định (máy chủ giữ nguyên)."""
    name, sname = LANG_NAMES.get(lang, lang), LANG_NAMES.get(src, src)
    sysmsg = (f"You are a senior {name} editor double-checking another reviewer. You get a {sname} SOURCE passage, its {name} "
              "TRANSLATION and one COMPLAINT about the translation. Decide if the complaint points to a real error of MEANING: "
              "wrong fact, number, name, date or negation; a word translated with the wrong sense; information missing from or "
              "added to the translation. Style, word choice that keeps the meaning, punctuation, formatting and harmless "
              "rephrasing are NOT errors. Vague complaints you cannot pin to an exact place are NOT errors.\n"
              "Reply JSON {\"real\": true|false, \"quote\": \"\", \"missing\": \"\", \"why\": \"\"}:\n"
              "- real: true only if you are sure the meaning is wrong.\n"
              "- quote: if real, copy the EXACT wrong words from the TRANSLATION (verbatim substring); else \"\".\n"
              "- missing: if the error is that something was left out, copy the EXACT omitted words from the SOURCE; else \"\".\n"
              "- why: one short sentence in Vietnamese.")
    out = []
    for it in items:
        if (it.get("level") or "ai") != "ai":
            continue
        tr, sr = TAG_RE.sub("", str(it.get("out") or "")), TAG_RE.sub("", str(it.get("src") or ""))
        user = json.dumps({"SOURCE": sr, "TRANSLATION": tr, "COMPLAINT": str(it.get("problem") or ""),
                           "complaint_quote": str(it.get("quote") or ""), "suggested_fix": str(it.get("fix") or "")}, ensure_ascii=False)
        v = {"n": it.get("n"), "real": False, "quote": "", "missing": "", "why": ""}
        try:
            raw = _chat([{"role": "system", "content": sysmsg}, {"role": "user", "content": user}], temperature=0.0,
                        fmt=_VERIFY_SCHEMA, max_out=400, seed=SEED)
            raw = re.sub(r"^```\w*\n?|```\s*$", "", raw.strip()).strip()
            r = json.loads(raw)
            q, m = str(r.get("quote") or "").strip(), str(r.get("missing") or "").strip()
            norm = lambda x: re.sub(r"[\s\W_]+", "", x.lower())  # noqa: E731
            # Trích dẫn phải có thật (như máy chủ kiểm lại): không trích được chỗ sai -> không tính là lỗi
            real = bool(r.get("real")) and ((q and norm(q) in norm(tr)) or (m and norm(m) in norm(sr)))
            v.update(real=bool(real), quote=q if real else "", missing=m if real else "", why=str(r.get("why") or "")[:200])
        except Exception:  # noqa: BLE001 - trả lời hỏng: giữ lời chê (an toàn), máy chủ quyết theo trích dẫn
            v.update(real=True, quote=str(it.get("quote") or ""), why="máy thẩm định không trả lời được")
        out.append(v)
        PROGRESS.tick(sr)
    return out


def translate_text(text: str, lang: str, kind: str = "text", retries: int = 3, src: str = "vi", depth: int = 0) -> str:
    """Dịch một đoạn đã thay thẻ giả. Sai thẻ / sai ràng buộc -> báo lại cho model sửa (tối đa `retries` lần);
    cuối cùng nếu chỉ thiếu thẻ định dạng inline thì bỏ định dạng đó, nhưng vẫn phải qua mọi kiểm tra nội dung."""
    if not text.strip() or not re.search(r"[^\W\d_]", TAG_RE.sub("", text)):
        PROGRESS.tick(text)
        return text  # chỉ có thẻ/khoảng trắng/số
    # Thẻ giữ chỗ ở đầu/cuối đoạn không cần gửi cho model
    m = re.match(r"^((?:\s|<x\d+/>)*)(.*?)((?:\s|<x\d+/>)*)$", text, re.S)
    if m.group(1) or m.group(3):
        return m.group(1) + translate_text(m.group(2), lang, kind, retries, src, depth) + m.group(3)
    hit = _cache_get(text, lang, kind, src)
    if hit is not None:
        PROGRESS.tick(text)
        return _keep_space(text, hit)
    strict = (src == "vi" and lang != "vi") or (src == "en" and lang != "en" and STRICT_EN)
    if strict and src == "vi":
        _collect_names(TAG_RE.sub(" ", text))
    musts = _musts(text, lang, src) if strict else []
    # Tiêu đề tiếng Anh viết hoa mọi chữ: không dò tên lạ theo chữ hoa được
    soft = [x for x in (_soft_names(text, lang) if strict and src == "vi" else []) if x not in musts]
    plain = TAG_RE.sub("", text).strip()
    if len(plain) <= 80 and not re.search(r"[.!?。]\s*$", plain):
        kind = "heading or short label (translate only these words)"
    plain_in = plain
    locks: dict[str, str] = {}  # thẻ khoá dự phòng -> chữ điền lại (tên model cứ phiên âm sai)

    def build(locks: dict) -> tuple[list, list | None, str]:
        """Hội thoại mới (không kèm câu trả lời sai trước đó). Thẻ khoá thay đúng chữ gốc trong phần chữ (ngoài thẻ)."""
        locked = text
        if locks:
            back = {v[0]: k for k, v in locks.items()}
            rx = re.compile("|".join(re.escape(x) for x in sorted(back, key=len, reverse=True)))
            parts = re.split(r"(</?g\d+>|<x\d+/>)", locked)
            locked = "".join(rx.sub(lambda mm: back[mm.group(0)], p) if i % 2 == 0 else p for i, p in enumerate(parts))
        # Chế độ câu: một đoạn liền (không xuống dòng) -> mảng câu đánh số, trả đúng số câu
        sents = _sentences(locked) if strict and "\n" not in locked.strip() else None
        sysmsg = _system(lang, kind, src, TAG_RE.sub(" ", text))
        free = [(a_, b_) for a_, b_ in musts + soft if not any(v[0] == a_ for v in locks.values())]
        if free:
            sysmsg += ("- Write these exactly as given (dates, times, names): "
                       + "; ".join(f"{a_} → {b_}" for a_, b_ in free if a_ != b_)
                       + ("; keep unchanged: " + ", ".join(a_ for a_, b_ in free if a_ == b_) if any(a_ == b_ for a_, b_ in free) else "")
                       + ".\n")
        if locks:
            # Không nói thẻ là tên gì: biết tên thì model tự dịch/phiên âm (OpenAI -> 오픈AI) và bỏ thẻ, hỏng mãi (thử 15/12)
            sysmsg += ("- Tags like " + ", ".join(locks) + " stand for proper names. Copy each tag unchanged, exactly once, "
                       "where that name belongs in the sentence. Never translate, transliterate or write the name yourself.\n")
        if len(plain_in) <= 120 and re.search(r"[?？]\s*$", plain_in):
            # Tiêu đề mục dạng câu hỏi: model hay viết thành câu khẳng định (17/12 #103683 ja: 12 lần liền)
            sysmsg += ("- This input is a QUESTION (a section heading). The translation must be the same question, asked as a "
                       "question and ending with a question mark (？ in Chinese/Japanese). Do not turn it into a statement.\n")
        if sents is not None:
            sysmsg += ("- The input is JSON {\"sentences\": [...]}. Reply with JSON {\"translations\": [...]} containing exactly "
                       f"{len(sents)} item(s): item k is the translation of sentence k only. Never merge, split, add or drop items.\n")
            user = json.dumps({"sentences": sents}, ensure_ascii=False)
        else:
            user = locked
        return [{"role": "system", "content": sysmsg}, {"role": "user", "content": user}], sents, locked

    msgs, sents, locked = build(locks)

    def clean(raw: str) -> str:
        if sents is not None:
            try:
                arr = json.loads(raw).get("translations")
            except (ValueError, AttributeError):
                raise TranslateError("không trả JSON {\"translations\": [...]} hợp lệ")
            if not isinstance(arr, list) or len(arr) != len(sents) or not all(isinstance(x, str) and x.strip() for x in arr):
                raise TranslateError(f"phải trả đúng {len(sents)} câu dịch, mỗi câu tương ứng một câu gốc (không thêm, bớt, gộp)")
            # Câu gốc có dấu kết thúc mà câu dịch không có (model hay bỏ dấu chấm khi trả mảng): thêm lại cho khỏi dính câu
            end = "。" if lang in ("zh", "zh-tw", "ja") else "."
            arr = [x.rstrip() + end if re.search(r"[.!?…]\s*$", TAG_RE.sub("", s_)) and not re.search(
                r"[.!?…。！？:;：；\"'”’»)\]]\s*$", TAG_RE.sub("", x)) else x for x, s_ in zip(arr, sents)]
            raw = _join(arr, lang)
        out = _fix_tags(raw)
        keep = set(TAG_RE.findall(locked))
        out = TAG_RE.sub(lambda mm: mm.group(0) if mm.group(0) in keep else "", out)  # thẻ model tự bịa -> bỏ
        # thẻ model lặp lại nhiều hơn bản gốc (vd. <x1/> hai lần): giữ đúng số lần, bỏ phần thừa ở sau
        want_n = {tg: locked.count(tg) for tg in keep}
        seen_n: dict = {}
        def _dedupe(mm):
            tg = mm.group(0); seen_n[tg] = seen_n.get(tg, 0) + 1
            return tg if seen_n[tg] <= want_n.get(tg, 0) else ""
        out = TAG_RE.sub(_dedupe, out)
        for k, v in locks.items():  # thẻ khoá -> tên chuẩn
            out = out.replace(k, v[1])
        # URL / tên miền model tự thêm (URL thật của bài đã là thẻ giữ chỗ): xoá ngay, không bắt dịch lại. Trước đây chỉ xoá khi
        # đoạn gốc không có chữ "http", nên đoạn có link thật thì link tự thêm lọt qua rồi bị đánh hỏng (18/12)
        keep_urls = set(URL_RE.findall(text))
        for u in sorted({x.rstrip(".,;:!?") for x in URL_RE.findall(out)} - {x.rstrip(".,;:!?") for x in keep_urls}, key=len, reverse=True):
            out = re.sub(r"\s*\(?\s*" + re.escape(u) + r"\s*\)?", "", out)
        out = out.strip()
        if "\n" not in text.strip():  # một đoạn liền: model tự xuống dòng -> nối lại
            out = re.sub(r"\s*\n\s*", " ", out.strip())
        if strict and src == "vi":
            out = _fix_known(out, plain_in, lang)
        if lang not in ("zh", "zh-tw", "ja", "ko"):  # dấu câu toàn chiều rộng model chép nhầm sang chữ Latin ("đến từ đâu？")
            out = re.sub(r"\s*([？！，；：])(\s?)", lambda m: "?!,;:"["？！，；：".index(m[1])] + (m[2] or (" " if m.end() < len(m.string) and m.string[m.end()] not in "<\"”" else "")), out)
        return _apply_learned(out, plain_in, lang) if lang != src else out  # lỗi cũ đã học: tự sửa, không gọi AI

    def verify(out: str, marks_src: str) -> str:
        _check_marks(marks_src, out)
        miss = [f"«{a_}» → «{b_}»" for a_, b_ in musts if not _must_ok(a_, b_, out, lang)]
        if miss:
            raise TranslateError("thiếu hoặc viết sai (phải viết đúng): " + "; ".join(miss[:6]))
        plain_out = TAG_RE.sub("", out).strip()
        if (len(plain_in) <= 20 and not re.search(r"[.!?。！？]\s*$", plain_in)
                and re.search(r"[.!?。！？]\s*$", plain_out) and len(plain_out) > 2 * len(plain_in) + 4):
            raise TranslateError("bản gốc là nhãn ngắn nhưng bản dịch là cả câu: chỉ dịch đúng các chữ đó")
        # Câu ngắn (<= 40 ký tự) được phép chứa tên riêng tiếng Việt, nhưng trả nguyên văn bản gốc là chưa dịch
        if lang != "vi" and _vi_left(plain_in, plain_out, lang) and (len(out) > 40 or _norm(plain_out) == _norm(plain_in)):
            # Chỉ rõ các chữ còn sót để lần thử lại sửa đúng chỗ (trước đây chỉ báo chung -> model lặp lại lỗi)
            names = {w for w in _WORD_RE.findall(plain_in) if w[:1].isupper()}
            left = [w for w in dict.fromkeys(_WORD_RE.findall(plain_out)) if w not in names and w.lower() not in _LOAN_WORDS
                    and _has_vietnamese(w, lang)]
            raise TranslateError("còn chữ tiếng Việt trong bản dịch" + (": " + ", ".join(left[:8]) + " (dịch hết các chữ này)" if left else ""))
        why = _script_issue(plain_in, plain_out, lang, src) or _lines_issue(text, out)
        if not why and strict and src == "en":
            why = _untranslated_en(plain_in, plain_out, lang)
        if why:
            raise TranslateError(why)
        if len(plain_out) > max(40, (8 if lang == "vi" else 4) * len(plain_in)):  # Trung/Nhật/Hàn -> Việt dài hơn nhiều lần
            raise TranslateError("bản dịch dài bất thường so với bản gốc")
        if strict:
            why = _added_text(plain_in, plain_out, lang, src)
            if why:
                raise TranslateError(why)
            if lang in NUM_CHECK_LANGS:
                gone = _lost_nums(plain_in, plain_out, lang, src)
                if gone:
                    raise TranslateError("bản dịch thiếu số của bản gốc (" + ", ".join(gone[:5]) + "): giữ đủ mọi con số")
            if src == "en" and STRICT_EN:
                gone = _lost_amounts(plain_in, plain_out, lang)
                if gone:
                    good = dict(x.split(" → ") for x in _amounts_hint_en(plain_in, lang).split("; ") if x)
                    raise TranslateError("sai hoặc thiếu số tiền: " + "; ".join(f"{g} → {good.get(g, 'đúng giá trị')}" for g in gone[:5]))
        return out

    def polish(draft: str) -> str:
        """Biên tập lại bản dịch đã qua kiểm tra cho tự nhiên; bản biên tập trượt kiểm tra / đổi số / dài ngắn bất thường -> giữ bản dịch."""
        if not (POLISH and strict and src == "vi" and kind in POLISH_KINDS and len(plain_in) >= POLISH_MIN):
            return draft
        try:
            raw = _chat([{"role": "system", "content": _polish_system(lang, text)},
                         {"role": "user", "content": json.dumps({"source": text, "draft": draft}, ensure_ascii=False)}],
                        temperature=0.0, fmt="json", seed=SEED)
            raw = re.sub(r"^```\w*\n?|```$", "", raw.strip()).strip()
            ed = json.loads(raw).get("text")
            if not isinstance(ed, str) or not ed.strip():
                return draft
            ed = _fix_tags(ed.strip()).replace("&apos;", "'")
            if "\n" not in text.strip():
                ed = re.sub(r"\s*\n\s*", " ", ed)
            ed = verify(ed, text)
            if _nums(ed) != _nums(draft):
                return draft
            a_, b_ = len(TAG_RE.sub("", draft)), len(TAG_RE.sub("", ed))
            if b_ < 0.8 * a_ or b_ > 1.15 * a_:  # biên tập không được thêm/bớt ý (thử 14/12: tự thêm câu giải thích thuật ngữ)
                return draft
            PROGRESS.polished += ed != draft
            return ed
        except Exception:  # noqa: BLE001 - biên tập là bước thêm, lỗi gì cũng giữ bản dịch
            return draft

    def soft_fix(final: str) -> str:
        """Tên lạ bị phiên âm: thử thay lại chữ Latin; không được thì giữ bản dịch (không đánh hỏng vì tên lạ)."""
        bad = [(a_, b_) for a_, b_ in soft if not _must_ok(a_, b_, final, lang)]
        if not bad:
            return final
        cand = _fix_renderings(final, bad, lang)
        if cand == final:
            return final
        try:
            return verify(cand, text)
        except TranslateError:
            return final

    def finish(good: str) -> str:
        if FAILSEGS and text in FAILSEGS:
            learn_from_failseg(text, lang, good)
        final = soft_fix(polish(good))
        PROGRESS.tick(text)
        _cache_put(text, lang, kind, src, final)
        return _keep_space(text, final)

    last, out, attempt, used_lock, fixed_names, fixed_frags = None, "", 0, False, False, False
    tag_out = ""  # lần thử gần nhất chỉ trượt vì thiếu thẻ: dùng cho phương án cuối
    while attempt < retries + (1 if used_lock else 0):
        # Lần đầu: nhiệt độ 0, seed cố định (ổn định). Thử lại: đổi seed và tăng nhiệt độ, không thì model lặp y câu sai
        heat = attempt + RETRY_ROUND
        raw = _chat(msgs, temperature=0.0 if heat == 0 else min(0.9, 0.3 * heat), fmt="json" if sents is not None else None,
                    seed=SEED + attempt + 100 * RETRY_ROUND)
        attempt += 1
        try:
            out = clean(raw)
            return finish(verify(out, text))
        except TranslateError as e:
            last = e
            PROGRESS.retries += 1
            # Tên bị viết khác (tự phiên âm / lệch tên bản địa đã duyệt): tìm chuỗi đó trong bản dịch và thay, rồi kiểm lại
            if "phải viết đúng" in str(e) and out and not fixed_names:
                fixed_names = True
                bad = [(a_, b_) for a_, b_ in musts if not _must_ok(a_, b_, out, lang) and not re.search(r"\d", a_)]
                if bad:
                    cand = _fix_renderings(out, bad, lang)
                    if cand != out:
                        try:
                            return finish(verify(cand, text))
                        except TranslateError:
                            pass
            # Sót chữ Hán / kana / Hàn / Kirin / tiếng Việt: hỏi riêng nghĩa của các cụm đó rồi thay đúng chỗ, giữ phần
            # còn lại (dịch lại cả đoạn thì model hay sửa chỗ này hỏng chỗ khác; 16/12: ~30 bài thất bại vì lỗi này)
            if out and not fixed_frags:
                frags = _foreign_frags(plain_in, TAG_RE.sub("", out), lang)
                # Bản dịch phần lớn chưa dịch (16/12 #43622 ko: cả câu còn tiếng Việt): thay từng cụm không cứu được
                if frags and sum(map(len, frags)) <= 0.5 * len(TAG_RE.sub("", out)):  # 18/12: 0,25 -> 0,5 (cả mệnh đề tiếng Trung sót)
                    fixed_frags = True
                    cand = _fix_frags(out, frags, plain_in, lang)
                    if cand != out:
                        try:
                            return finish(verify(cand, text))
                        except TranslateError:
                            pass
            if str(e).startswith("thẻ lệch") and out:
                tag_out = out
            missing = [(a_, b_) for a_, b_ in musts if not _must_ok(a_, b_, out or "", lang)] if out else []
            # Chỉ sai tên phải giữ chữ gốc (model tự phiên âm): lần thử lại đầu chỉ nhắc viết đúng chữ Latin, giữ ngữ cảnh
            # câu; thẻ khoá làm model mất nghĩa tên (thử 15/12: "Говорящий в Сан-Франциско <x901/>") nên để làm cuối.
            names_err = "phải viết đúng" in str(e)
            keep_only = names_err and bool(missing) and all(a_ == b_ for a_, b_ in missing)
            if "phải viết đúng" in str(e) and missing and not used_lock and not (keep_only and attempt == 1):
                # Tên / ngày bị viết sai: khoá đúng các cụm đó bằng thẻ, hỏi lại từ đầu (không kèm câu sai). Khoá cả các tên
                # giữ chữ gốc đã viết đúng: chỉ khoá phần sai thì model hay đánh rơi phần còn lại
                used_lock = True
                lock_list = missing + [(a_, b_) for a_, b_ in musts if a_ == b_ and (a_, b_) not in missing and not _DATE_SRC_RE.search(a_)]
                locks = {f"<x{LOCK_ID0 + i + 1}/>": (a_, b_) for i, (a_, b_) in enumerate(lock_list)}
                msgs, sents, locked = build(locks)
                continue
            if names_err and used_lock and missing:
                # Đã khoá tên mà model vẫn bỏ thẻ/tên: hội thoại mới (nhiệt độ cao hơn). Nối tiếp hội thoại thì model chép lại
                # y câu sai (17/12 #152416 zh-tw: 3 lần liền bỏ «Hack3D»)
                msgs = build(locks)[0]
                continue
            if keep_only:
                e = TranslateError(str(e) + ". Write these names exactly in their original Latin letters, never transliterated: "
                                   + ", ".join(a_ for a_, _ in missing))
            # Câu hỏi bị dịch thành câu khẳng định: cũng hội thoại mới (17/12 #103683 ja: 12 lần liền chép lại cùng một câu)
            if re.match(r"còn chữ tiếng Việt|bản dịch lẫn chữ|bản dịch không có chữ|bản gốc là câu hỏi", str(e)):
                # Chưa dịch / lẫn ngôn ngữ khác: hội thoại mới (nhiệt độ cao hơn ở lần sau). Nhắc lỗi trong cùng hội thoại
                # thì model chép lại y bản sai (16/12: 3 lần liền cùng "satış动机", cùng câu tiếng Việt)
                msgs = build(locks)[0]
                continue
            if names_err:
                # Nhắc đủ mọi cụm bắt buộc, không chỉ cụm đang sai: trước đây sửa tên này thì model làm rơi tên khác
                # (16/12 #43618: sửa "Vera Rubin" thì mất "NVL72")
                e = TranslateError(str(e) + ". Keep ALL of these in the corrected translation: " + "; ".join(
                    (f"{a_} → {b_}" if a_ != b_ else a_) for a_, b_ in musts
                    if not any(v[0] == a_ for v in locks.values())))
            lost_tags = [k for k in locks if k not in _fix_tags(raw)]
            if lost_tags:
                # Đã khoá tên bằng thẻ mà model bỏ thẻ: nói đúng thẻ bị mất (nói tên thì model viết tên thay vì thẻ)
                e = TranslateError(str(e) + ". These tags are missing from your answer, put each back exactly once where it "
                                   "belongs: " + ", ".join(lost_tags))
            msgs += [{"role": "assistant", "content": raw},
                     {"role": "user", "content": f"Problem: {e}. Return the complete corrected translation of the original input, "
                      "keeping every tag from the input exactly once (paired tags wrap the matching words)"
                      + (f", as JSON {{\"translations\": [...]}} with exactly {len(sents)} items." if sents is not None else
                         ". Output only the translation.")}]
    # Phương án cuối: bỏ định dạng của các cặp gN bị thiếu, giữ phần còn lại (vẫn phải qua kiểm tra nội dung)
    cand = tag_out or out
    miss = _missing_pairs(text, cand) if cand else []
    if miss:
        # Trước khi bỏ định dạng: chữ trong cặp thẻ (tên sàn, tên link…) còn đúng một lần trong bản dịch thì bọc thẻ lại
        # quanh chữ đó, giữ được link (18/12 data ja: "<g252>Fraxswap (Ethereum)</g252>" rơi cả cặp thẻ, chữ vẫn còn)
        rewrapped = _rewrap_pairs(text, cand, miss)
        if rewrapped != cand:
            try:
                final = verify(rewrapped, text)
                PROGRESS.tick(text)
                _cache_put(text, lang, kind, src, final)
                return _keep_space(text, final)
            except TranslateError:
                pass
        strip_re = r"</?(%s)>" % "|".join(sorted(miss))
        reduced = re.sub(strip_re, "", text)
        bare = re.sub(strip_re, "", cand)
        for _ in range(2):
            try:
                final = verify(bare, reduced)
                PROGRESS.tick(text)
                _cache_put(text, lang, kind, src, final)
                return _keep_space(text, final)
            except TranslateError as e2:
                # Thẻ lệch che mất lỗi tên (17/12 #43637 ja: rơi thẻ và "Micro1" -> "マイクロ1"): thay lại tên rồi kiểm lần nữa
                bad = [(a_, b_) for a_, b_ in musts if not _must_ok(a_, b_, bare, lang)
                       and not (a_ != b_ and re.search(r"\d", b_))]  # ngày/giờ viết lại theo ngôn ngữ: không thay kiểu này
                fixed = _fix_renderings(bare, bad, lang) if "phải viết đúng" in str(e2) and bad else bare
                if fixed == bare:
                    break
                bare = fixed
    # Claude sửa riêng đoạn này (FIX_CHAT), rồi học cách sửa từ bản hỏng của Qwen để lần sau tự sửa
    if FIX_CHAT is not None and depth == 0:
        qwen_out = tag_out or out
        try:
            locks = {}  # clean() đọc locks / sents / locked của hội thoại hiện tại: đổi sang hội thoại không khoá tên
            cmsgs, sents, locked = build(locks)
            cmsgs[0] = {"role": "system", "content": cmsgs[0]["content"] + f"- Another translator's attempt was rejected: {last}. "
                        "Avoid that mistake.\n"}
            craw = FIX_CHAT(cmsgs, temperature=0.0, fmt="json" if sents is not None else None,
                            max_out=max(1024, int(len(text) * 2.5) + 512))
            craw = re.sub(r"^```\w*\n?|```\s*$", "", craw.strip()).strip()
            good = verify(clean(craw), text)
            FIX_STATS["claude"] += 1
            learn_from(text, lang, qwen_out, good, FIX_CHAT)
            return finish(good)
        except Exception:  # noqa: BLE001 - Claude cũng không sửa được / lỗi mạng: tiếp các phương án cũ
            FIX_STATS["claude_fail"] += 1
    # Đoạn dài model cứ để nguyên tiếng Việt / lẫn ngôn ngữ khác (16/12 #43622 ko: 3 lần liền trả lại câu tiếng Việt,
    # còn nửa đoạn thì dịch tốt): chia đôi theo ranh giới câu, dịch từng nửa
    # Đoạn dài làm model lặp chữ tới hết trần (JSON bị cắt) hoặc gộp/bớt câu (17/12 #43631 tr): chia đôi cũng cứu được
    if strict and depth < 2 and re.match(r"còn chữ tiếng Việt|bản dịch lẫn chữ|bản dịch không có chữ|không trả JSON|phải trả đúng|thiếu hoặc viết sai", str(last)):
        parts = _sentences(text) if "\n" not in text.strip() else []
        cut = next((k for k in sorted(range(1, len(parts)), key=lambda k: abs(k - len(parts) / 2))
                    if not _open_pairs(" ".join(parts[:k]))), None)
        if cut:
            a_ = translate_text(" ".join(parts[:cut]), lang, kind, retries, src, depth + 1)
            b_ = translate_text(" ".join(parts[cut:]), lang, kind, retries, src, depth + 1)
            final = _join([a_, b_], lang)
            _cache_put(text, lang, kind, src, final)
            return _keep_space(text, final)
    if depth == 0 and (tag_out or out):  # bản sai gửi lên máy chủ (worker.py) để máy Haiku làm lại rồi học quy tắc
        FAILED_OUT.append({"lang": lang, "src": text, "out": tag_out or out, "error": str(last)[:500]})
    raise TranslateError(f"dịch thất bại sau {attempt} lần: {last}")


def _keep_space(src: str, out: str) -> str:
    lead = src[: len(src) - len(src.lstrip())]
    trail = src[len(src.rstrip()):]
    return lead + out.strip() + trail


def _open_pairs(s: str) -> bool:
    """Còn cặp <gN> mở chưa đóng trong s (cắt ở đây sẽ tách đôi cặp thẻ)."""
    return bool(set(re.findall(r"<(g\d+)>", s)) - set(re.findall(r"</(g\d+)>", s)))


def _chunks(protected: str, limit: int = 2500) -> list[str]:
    """Cắt theo ranh giới khối (ký hiệu đứng đầu dòng / dòng trống) để mỗi lần gửi <= limit ký tự."""
    parts = re.split(r"(\n\s*\n)", protected)
    out, cur = [], ""
    for p in parts:
        if len(cur) + len(p) > limit and cur and not _open_pairs(cur):
            out.append(cur)
            cur = ""
        if len(p) > limit:  # đoạn quá dài: cắt theo câu
            for s in re.split(r"(?<=[.!?。])\s+", p):
                if len(cur) + len(s) > limit and cur and not _open_pairs(cur):
                    out.append(cur)
                    cur = ""
                cur += s + " "
        else:
            cur += p
    if cur:
        out.append(cur)
    return out


BLOCK_RE = re.compile(r"<!--|\[/?[a-zA-Z_][\w-]*[\s/\]]|<\/?(p|h[1-6]|li|ul|ol|div|table|thead|tbody|tr|td|th|blockquote|figure|figcaption|section|article|header|footer|pre|hr|br)\b", re.I)


def translate_html(html: str, lang: str, kind: str = "article body", src: str = "vi") -> str:
    """Tách theo khối (đoạn, tiêu đề, mục danh sách, ô bảng, shortcode…): thẻ khối không đi qua model;
    mỗi khối chỉ gửi phần chữ kèm thẻ inline (<gN>…</gN>) và vài thẻ giữ chỗ nhỏ (entity, ảnh, link trần)."""
    if not html or not html.strip():
        return html
    protected, saved = protect(html)
    # tách theo thẻ giữ chỗ mà bản gốc là thẻ khối / comment / shortcode
    parts = re.split(r"(<x\d+/>)", protected)
    out = []
    buf = ""
    for part in parts:
        if re.fullmatch(r"<x\d+/>", part) and BLOCK_RE.search(saved.get(part, "")) and not _open_pairs(buf):
            if buf:
                out.append(_translate_segment(buf, lang, kind, src))
                buf = ""
            out.append(part)
        else:
            buf += part
    if buf:
        out.append(_translate_segment(buf, lang, kind, src))
    return restore("".join(out), saved)


def _translate_segment(seg: str, lang: str, kind: str, src: str = "vi") -> str:
    if len(seg) <= 2500:
        return translate_text(seg, lang, kind, src=src)
    return "".join(translate_text(ch, lang, kind, src=src) for ch in _chunks(seg))


_SC_TAG = re.compile(r"\[[a-zA-Z_][^\[\]]*\]")
_SC_ATTR = re.compile(r'(\w+)="([^"]*)"')
_B64 = re.compile(r"^[A-Za-z0-9+/]{8,}={0,2}$")


def needs_tr(v: str, src: str = "vi") -> bool:
    """Chữ trong thuộc tính (alt, title, nhãn) có cần dịch không: tiếng Việt nhìn dấu; tiếng Anh là cụm từ 2 chữ trở lên."""
    if src == "vi":
        return _has_vietnamese(v)
    return len(re.findall(r"[A-Za-z][A-Za-z'’]+", v)) >= 2 and " " in v.strip() and _low_words(v) >= 1


_SC_TEXT_ATTRS = {"title", "custom_title", "caption", "text", "description", "alt", "label", "heading", "subtitle", "button_text"}


def translate_shortcode_attrs(content: str, lang: str, src: str = "vi") -> str:
    """Chữ nằm trong thuộc tính shortcode của composer tagDiv: dạng base64(urlencode(html)) hoặc chữ thường.
    Chỉ dịch giá trị có chữ tiếng Việt; CSS/JSON/ID giữ nguyên."""
    import base64
    from urllib.parse import quote, unquote

    def attr(m):
        name, val = m.group(1), m.group(2)
        if _B64.match(val):
            try:
                raw = base64.b64decode(val, validate=True).decode("utf-8")
            except Exception:
                return m.group(0)
            is_url = unquote(raw) != raw
            text = unquote(raw) if is_url else raw
            if src != "vi" or not _has_vietnamese(text) or text.lstrip().startswith("{"):
                return m.group(0)
            out = translate_html(text, lang, "website text")
            enc = quote(out, safe="~()*!.'") if is_url else out
            return f'{name}="{base64.b64encode(enc.encode()).decode()}"'
        if _has_vietnamese(val) if src == "vi" else (name.lower() in _SC_TEXT_ATTRS and needs_tr(val, src)):
            out = translate_html(val, lang, "website label", src)
            return f'{name}="{out.replace(chr(34), "&quot;").replace("]", "&#93;").replace("[", "&#91;")}"'
        return m.group(0)

    return _SC_TAG.sub(lambda t: _SC_ATTR.sub(attr, t.group(0)), content)


def slugify(title_en: str, maxlen: int = 80) -> str:
    s = unicodedata.normalize("NFKD", title_en.replace("đ", "d").replace("Đ", "D")).encode("ascii", "ignore").decode().lower()
    s = re.sub(r"[^a-z0-9]+", "-", s).strip("-")
    return s[:maxlen].rstrip("-") or "post"


def make_slug(title: str, lang: str) -> str:
    """Slug ngắn (3-7 từ) theo ngôn ngữ của bản dịch: en/es/pt/fr/de/tr chữ Latin không dấu; zh/zh-tw/ko/ja/ru chữ bản địa.
    Model rút gọn tiêu đề thành cụm từ khoá (như slug tiếng Việt do biên tập đặt); lỗi thì cắt từ tiêu đề."""
    title = re.sub(r"https?://\S+", "", title or "").strip()
    if not title:
        return ""
    sysmsg = (f"Write a short URL slug in {LANG_NAMES[lang]} for the user's headline: the 3-6 most important keywords "
              "taken only from the headline (never add words or ideas that are not in it), lowercase, words joined by hyphens, no punctuation, no quotes, no explanation. "
              + ("Use only ASCII letters a-z and digits (drop accents)." if lang in ("en", "vi") or lang in LATIN_DIACRITIC_LANGS else
                 f"Write it in {LANG_NAMES[lang]} script; keep brand names and tickers in Latin letters."))
    try:
        out = _chat([{"role": "system", "content": sysmsg}, {"role": "user", "content": title}], temperature=0.1).splitlines()[0]
    except Exception:  # noqa: BLE001
        out = title
    if lang in ("en", "vi") or lang in LATIN_DIACRITIC_LANGS:  # chữ Latin: slug không dấu như tiếng Anh
        s = slugify(out, 60)
        return s if len(s) >= 3 else slugify(title, 60)
    s = re.sub(r"[^\w]+", "-", out.lower(), flags=re.U).strip("-_")
    s = re.sub(r"[-_]{2,}", "-", s)
    if len(s) > 40:  # cắt ở ranh giới từ
        s = s[:41].rsplit("-", 1)[0] if "-" in s[:41] else s[:40]
    s = s.strip("-")
    return s if len(s) >= 2 else slugify(title, 60)


_ALT_RE = re.compile(r'(<img\b[^>]*?\s(?:alt|title)=")([^"]*)(")', re.I)


def translate_img_attrs(html: str, lang: str, src: str = "vi") -> str:
    """alt/title của ảnh trong nội dung (thẻ được giữ nguyên khi dịch nên alt vẫn là tiếng của bản gốc)."""
    def sub(m):
        v = m.group(2)
        if not v.strip() or not needs_tr(v, src):
            return m.group(0)
        try:
            t = translate_text(v, lang, "image alt text", src=src).replace('"', "&quot;")
        except Exception:  # noqa: BLE001
            return m.group(0)
        return m.group(1) + t + m.group(3)
    return _ALT_RE.sub(sub, html)


def translate_post(post: dict, lang: str) -> dict:
    """post: {title, content, excerpt, seo_title, seo_desc, image_alts:{id:alt}, from: tiếng của bản gốc (mặc định vi)}."""
    global POST_TERMS, POST_TERMS_LANG
    src = post.get("from") or "vi"
    POST_TERMS, POST_TERMS_LANG = {}, ""  # việc trước hỏng giữa chừng: không mang từ khoá của bài đó sang
    t0 = time.time()
    P = PROGRESS
    r = {}
    P.part = "tiêu đề"
    r["title"] = translate_text(post.get("title", ""), lang, "headline", src=src)
    if post.get("focus_kw"):
        # Từ khoá chính dịch theo tiêu đề trước, rồi dặn dùng đúng cụm đó ở phần còn lại (chỉ khi cụm có trong tiêu đề)
        P.part = "từ khoá chính"
        r["focus_kw"] = focus_keyword(post["focus_kw"], r, lang, src)
        kw_vi = post["focus_kw"].split(",")[0].strip()
        if r["focus_kw"] and r["focus_kw"].lower() in r["title"].lower() and kw_vi.lower() != r["focus_kw"].lower():
            POST_TERMS, POST_TERMS_LANG = {kw_vi: r["focus_kw"]}, lang
    P.part = "tóm tắt"
    r["excerpt"] = translate_html(post.get("excerpt", ""), lang, "summary", src)
    P.part = "nội dung"
    r["content"] = translate_img_attrs(translate_html(translate_shortcode_attrs(post.get("content", ""), lang, src), lang, src=src), lang, src)
    P.part = "SEO"
    r["seo_title"] = translate_text(post.get("seo_title", ""), lang, "SEO title (max 60 characters)", src=src) if post.get("seo_title") else ""
    r["seo_desc"] = translate_text(post.get("seo_desc", ""), lang, "SEO meta description (max 160 characters)", src=src) if post.get("seo_desc") else ""
    POST_TERMS, POST_TERMS_LANG = {}, ""
    if post.get("focus_kw") and not (r.get("focus_kw") and r["focus_kw"].lower() in (r["seo_title"] + "\n" + r["title"]).lower()):
        r["focus_kw"] = focus_keyword(post["focus_kw"], r, lang, src)
    P.part = "mô tả ảnh"
    r["image_alts"] = {k: translate_text(v, lang, "image alt text", src=src) for k, v in (post.get("image_alts") or {}).items() if v}
    r["seconds"] = round(time.time() - t0, 1)
    return r


_KW_SCHEMA = {"type": "object", "properties": {"keyword": {"type": "string"}}, "required": ["keyword"]}


def focus_keyword(kw: str, r: dict, lang: str, src: str = "vi") -> str:
    """Từ khoá chính Rank Math của bản dịch: cụm trong tiêu đề bản dịch mang nghĩa của từ khoá gốc, chép nguyên văn
    (Rank Math chấm điểm theo việc từ khoá có trong tiêu đề, mô tả, đoạn đầu, slug). Tên riêng có sẵn trong tiêu đề thì
    giữ nguyên; không lấy được cụm nào trong tiêu đề thì dịch riêng từ khoá (máy chủ chỉ lưu khi nó có trong tiêu đề)."""
    kw = (kw or "").split(",")[0].strip()
    if not kw:
        return ""
    titles = [x for x in (r.get("seo_title") or "", r.get("title") or "") if x]
    both = "\n".join(titles)
    if kw.lower() in both.lower():
        return kw
    name = LANG_NAMES.get(lang, lang)
    try:
        raw = _chat([{"role": "system", "content": f"You pick SEO focus keywords for {name} pages. Reply with JSON only."},
                     {"role": "user", "content": json.dumps({
                         "source_keyword": kw, "title": titles[0] if titles else "",
                         "task": f"Return the shortest phrase copied EXACTLY (same characters) from the {name} title that "
                                 f"means the same as the {LANG_NAMES.get(src, src)} source_keyword. If no part of the title matches, return \"\"."},
                         ensure_ascii=False)}], temperature=0.0, fmt=_KW_SCHEMA, max_out=80, seed=SEED)
        cand = str(json.loads(raw).get("keyword") or "").strip().strip("\"'«»“”「」")
    except Exception:  # noqa: BLE001
        cand = ""
    if cand and len(cand) <= 80 and cand.lower() in both.lower():
        return cand
    try:
        return translate_text(kw, lang, "SEO focus keyword (1-4 words)", src=src)
    except TranslateError:
        return ""


def translate_batch(texts: list[str], lang: str, kind: str = "website UI text") -> list[str | None]:
    """Dịch nhiều chuỗi ngắn trong một lần gọi (JSON vào/ra). Mục nào sai định dạng trả None
    để dịch riêng từng mục."""
    if not texts:
        return []
    prepared = [protect(x) for x in texts]
    payload = json.dumps([p for p, _ in prepared], ensure_ascii=False)
    sys = _system(lang, kind) + (
        "\nThe user sends a JSON array of Vietnamese UI strings from a crypto data website "
        "(buttons, labels, table headers, short sentences). Reply with ONLY a JSON array of the same length, "
        "translations in the same order. Keep every <xN/> tag of each item.")
    out = _chat([{"role": "system", "content": sys}, {"role": "user", "content": payload}], temperature=0.1)
    out = out.strip()
    if out.startswith("```"):
        out = re.sub(r"^```\w*\n?|```$", "", out).strip()
    try:
        arr = json.loads(out)
    except Exception:
        return [None] * len(texts)
    if not isinstance(arr, list) or len(arr) != len(texts):
        return [None] * len(texts)
    res = []
    for (p, saved), o in zip(prepared, arr):
        if not isinstance(o, str):
            res.append(None)
            continue
        o = _fix_tags(o)
        try:
            _check_marks(p, o)
            if _vi_left(TAG_RE.sub("", p), TAG_RE.sub("", o), lang) or len(TAG_RE.sub("", o)) > max(60, 5 * len(TAG_RE.sub("", p))):
                raise TranslateError("x")
            PROGRESS.tick(p)
            res.append(restore(o, saved))
        except TranslateError:
            res.append(None)
    return res


def translate_paragraphs(paras: list[str], lang: str = "vi", src: str = "auto",
                         kind: str = "news article paragraph", limit: int = 3000) -> list[str]:
    """Dịch danh sách đoạn văn bản thuần, giữ đúng số đoạn và thứ tự. Gom nhiều đoạn vào một lần gọi
    (JSON vào/ra) cho nhanh; đoạn nào lô trả sai thì dịch riêng đoạn đó."""
    out: list[str | None] = [None] * len(paras)
    batches, cur, n = [], [], 0
    for i, p in enumerate(paras):
        if cur and n + len(p) > limit:
            batches.append(cur)
            cur, n = [], 0
        cur.append(i)
        n += len(p)
    if cur:
        batches.append(cur)
    for b in batches:
        res = _json_batch([paras[i] for i in b], lang, src, kind) if len(b) > 1 else [None]
        for i, r in zip(b, res):
            if r is None:
                p, saved = protect(paras[i])
                r = restore(translate_text(p, lang, kind, src=src), saved)
            out[i] = r
    return out  # type: ignore[return-value]


def _json_batch(texts: list[str], lang: str, src: str, kind: str) -> list[str | None]:
    prepared = [protect(x) for x in texts]
    sys = _system(lang, kind, src) + (
        f"\nThe user sends a JSON array of {len(texts)} paragraphs of one article. Reply with ONLY a JSON array of the same "
        "length: the translation of each paragraph, in the same order. Keep every <xN/> tag of each item.")
    out = _chat([{"role": "system", "content": sys},
                 {"role": "user", "content": json.dumps([p for p, _ in prepared], ensure_ascii=False)}], temperature=0.1)
    out = out.strip()
    if out.startswith("```"):
        out = re.sub(r"^```\w*\n?|```$", "", out).strip()
    try:
        arr = json.loads(out)
    except Exception:
        return [None] * len(texts)
    if not isinstance(arr, list) or len(arr) != len(texts):
        return [None] * len(texts)
    res: list[str | None] = []
    for (p, saved), o in zip(prepared, arr):
        if not isinstance(o, str) or not o.strip():
            res.append(None)
            continue
        o = _fix_tags(o)
        try:
            _check_marks(p, o)
            plain_in, plain_out = TAG_RE.sub("", p), TAG_RE.sub("", o)
            if len(plain_out) > max(60, (8 if lang == "vi" else 5) * len(plain_in)):
                raise TranslateError("dài bất thường")
            if lang != "vi" and _vi_left(plain_in, plain_out, lang):
                raise TranslateError("còn tiếng Việt")
            PROGRESS.tick(p)
            res.append(restore(o, saved).strip())
        except TranslateError:
            res.append(None)
    return res


# ---------------------------------------------------------------- kiểm tra bản dịch (việc "review")

REVIEW_SYSTEM = (
    "You are a meticulous translation reviewer for a crypto and finance news website. You receive numbered pairs: "
    "a {src} SOURCE segment and its {lang} TRANSLATION.\n"
    "Report ONLY real errors:\n"
    "- meaning changed, wrong or reversed (e.g. rise/fall, buy/sell, negation lost);\n"
    "- wrong numbers, amounts, units, percentages, dates or years (convert units before judging: "
    "1,5 tỷ = 1.5 billion = 15亿 = 15億 = 15억 is CORRECT; 100 triệu = 100 million = 1亿 = 1억 is CORRECT);\n"
    "- wrong names, tickers or organisations;\n"
    "- information missing from, or added to, the translation: every sentence, fact, number, date, name and link of the "
    "SOURCE must be in the TRANSLATION, and the TRANSLATION must contain nothing else (no added years, sources, links, "
    "explanations, opinions or background);\n"
    "- a SOURCE question answered instead of translated;\n"
    "- a person, company, product or place replaced by a different one (e.g. Nvidia written as Naver);\n"
    "- text left untranslated, or written in the wrong language or script (e.g. Chinese characters in Japanese "
    "where Japanese would use katakana, Korean in Japanese, Vietnamese left in the translation).\n"
    "Check every pair sentence by sentence. Do NOT report style, word choice, punctuation or acceptable paraphrases "
    "that keep exactly the same meaning.\n"
    "Do NOT report: a different but standard spelling or transliteration of a name (フアン/ファン, 黄仁勋, Сэйлор, "
    "以太坊 for Ethereum, 比特币 for Bitcoin, or the name kept in Latin letters); a date or year just because you think it "
    "is in the future (today is {today}; the SOURCE is the truth for every date); anything you cannot point to in the "
    "TRANSLATION.\n"
    "Reply with JSON only: {{\"errors\": [{{\"i\": <pair number>, \"quote\": \"<the exact wrong words, copied character "
    "for character from that TRANSLATION>\", \"problem\": \"<short description in Vietnamese>\", "
    "\"fix\": \"<corrected {lang} translation of that segment>\"}}]}}. Use {{\"errors\": []}} when everything is correct."
)


# Khuôn JSON bắt buộc cho máy kiểm tra (Ollama "format" nhận JSON schema): model không thể trả chữ lạc khuôn
REVIEW_SCHEMA = {"type": "object", "required": ["errors"], "properties": {"errors": {"type": "array", "items": {
    "type": "object", "required": ["i", "problem"],
    "properties": {"i": {"type": "integer"}, "quote": {"type": "string"}, "problem": {"type": "string"}, "fix": {"type": "string"}}}}}}


def _salvage_errors(out: str):
    """JSON bị cắt giữa chừng (hết num_predict): giữ các lỗi đã viết trọn."""
    m = re.search(r'"errors"\s*:\s*\[', out or "")
    if not m:
        return None
    items, depth, start = [], 0, None
    for k in range(m.end(), len(out)):
        ch = out[k]
        if ch == "{":
            depth += 1
            start = k if depth == 1 else start
        elif ch == "}":
            depth -= 1
            if depth == 0 and start is not None:
                try:
                    items.append(json.loads(out[start:k + 1]))
                except Exception:
                    pass
    return {"errors": items}


def review_pairs(pairs: list[dict], lang: str, src: str = "vi", hints: list[str] | None = None, limit: int = 1500) -> list[dict]:
    """Đối chiếu từng cặp đoạn gốc / dịch, trả danh sách lỗi {i, problem, fix}. Chia lô theo độ dài."""
    sys_msg = REVIEW_SYSTEM.format(src=LANG_NAMES.get(src, src), lang=LANG_NAMES.get(lang, lang),
                                   today=time.strftime("%Y-%m-%d"))
    batches, cur, n = [], [], 0
    for p in pairs:
        size = len(p.get("src", "")) + len(p.get("out", ""))
        if cur and n + size > limit:
            batches.append(cur)
            cur, n = [], 0
        cur.append(p)
        n += size
    if cur:
        batches.append(cur)
    errors: list[dict] = []
    todo = list(batches)
    while todo:
        b = todo.pop(0)
        ids = {int(p["i"]) for p in b}
        user = "\n\n".join(f"[{p['i']}] SOURCE: {p['src']}\n[{p['i']}] TRANSLATION: {p['out']}" for p in b)
        own = [h for h in (hints or []) if any(f"{p.get('label')}:" in h for p in b)]
        if own:
            user += "\n\nAn automatic check flagged these (verify them, they may be false alarms):\n" + "\n".join(f"- {h}" for h in own)
        res = None
        for attempt in range(2):
            out = _chat([{"role": "system", "content": sys_msg}, {"role": "user", "content": user}],
                        temperature=0.0 if attempt == 0 else 0.2, fmt=REVIEW_SCHEMA, max_out=4096)
            try:
                res = json.loads(out)
            except Exception:
                res = _salvage_errors(out)
            if isinstance(res, dict) and isinstance(res.get("errors"), list):
                break
            res = None
        if res is None:
            if len(b) > 1:  # lô dài hay làm hỏng JSON: chia đôi rồi hỏi lại từng nửa (không làm lại cả việc)
                todo[:0] = [b[:len(b) // 2], b[len(b) // 2:]]
                continue
            raise TranslateError("máy kiểm tra không trả JSON hợp lệ")
        for e in res["errors"]:
            try:
                i = int(e.get("i"))
            except (TypeError, ValueError, AttributeError):
                continue
            if i in ids and str(e.get("problem") or "").strip():
                quote = str(e.get("quote") or "").strip()
                tr = next((str(p.get("out", "")) for p in b if int(p["i"]) == i), "")
                # Lỗi mà đoạn trích không có trong bản dịch: máy kiểm tra tự bịa -> bỏ (máy chủ cũng lọc lại)
                if quote and _norm(TAG_RE.sub("", quote)) not in _norm(TAG_RE.sub("", tr)):
                    continue
                errors.append({"i": i, "quote": quote[:300], "problem": str(e["problem"])[:300], "fix": str(e.get("fix") or "")[:1000]})
        PROGRESS.done += sum(plain_len(p.get("src", "")) for p in b)
    return errors
