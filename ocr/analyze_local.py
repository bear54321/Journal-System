# 本機整頁分析：只靠 OCR 的文字與位置，用規則推測篇目（不呼叫任何 API）
# 規則已精簡（2026-12-14）：整頁分析只看「明顯比其他字大的字」；目錄頁（toc）仍依行尾數字切出頁碼。
# 抓不到的頁一律回傳空陣列（前端會視為沿用前頁）。結果都應該由人逐頁核對。
import re

CN = "〇零一二兩三四五六七八九十百廿卅"
HEAD = re.compile(r"^第[%s0-9]+[章節編篇卷回部款項]" % CN)
HEAD_SPLIT = re.compile(r"^(第[%s0-9]+[章節編篇卷回部款項])\s*(.*)$" % CN)
CJK = re.compile(r"[㐀-䶿一-鿿豈-﫿]")


def _is_text(t):
    """是不是「真的文字」：古籍的句讀圈點（。）常被 OCR 讀成 OOCC、000、DOOODOO 這類字母數字，沒有漢字就不當作文字。"""
    t = t.replace(" ", "")
    if not t:
        return False
    n = len(CJK.findall(t))
    return n >= 1 and n / len(t) >= 0.5


NOISE = re.compile(r"^[0OoＯ○〇△▽▲AΔ\-—_\s]{1,8}$")
NUM_CN = re.compile(r"^[%s]{1,4}$" % CN)
ROLE = re.compile(r"^(.{2,10}?)(著|撰|譯|述|編|輯|纂|撰述|編譯|口述|筆述)$")
CN_DIGIT = {"〇": 0, "零": 0, "一": 1, "二": 2, "兩": 2, "三": 3, "四": 4, "五": 5, "六": 6, "七": 7, "八": 8, "九": 9}


def _to_arabic(s):
    s = s.strip()
    if re.fullmatch(r"\d{1,4}", s):
        return str(int(s))
    if not NUM_CN.match(s):
        return ""
    if "廿" in s or "卅" in s:
        base = 20 if "廿" in s else 30
        rest = s.replace("廿", "").replace("卅", "")
        return str(base + (CN_DIGIT.get(rest, 0) if rest else 0))
    if "百" in s:
        a, _, b = s.partition("百")
        n = (CN_DIGIT.get(a, 1) if a else 1) * 100
        if b:
            if "十" in b:
                x, _, y = b.partition("十")
                n += (CN_DIGIT.get(x, 1) if x else 1) * 10 + (CN_DIGIT.get(y, 0) if y else 0)
            else:
                n += sum(CN_DIGIT.get(c, 0) for c in b) if len(b) == 1 else int("".join(str(CN_DIGIT.get(c, 0)) for c in b))
        return str(n)
    if "十" in s:
        a, _, b = s.partition("十")
        return str((CN_DIGIT.get(a, 1) if a else 1) * 10 + (CN_DIGIT.get(b, 0) if b else 0))
    if len(s) == 1:
        return str(CN_DIGIT.get(s, 0)) if CN_DIGIT.get(s, 0) else ""
    try:
        return str(int("".join(str(CN_DIGIT[c]) for c in s)))
    except KeyError:
        return ""


def _fix_head(t):
    m = HEAD_SPLIT.match(t)
    return (m.group(1) + (" " + m.group(2) if m.group(2) else "")) if m else t


def analyze(items, W, H, thread=False, first=False):
    """整頁分析（規則已精簡，2026-12-14）：只留一條——整頁最大的字明顯比其他字大（1.8 倍以上）就當題名；
    其他情況回傳空陣列（前端會視為沿用前頁）。不找頁碼。thread、first 參數保留只是為了相容呼叫端。"""
    items = [i for i in items if i["score"] >= 0.5 and i["text"].strip() and not NOISE.match(i["text"].strip()) and _is_text(i["text"])]
    if not items:
        return {"articles": [], "printed_page": ""}
    vertical = sum(1 for i in items if i["h"] > i["w"] * 1.2) > len(items) / 2
    thick = (lambda i: i["w"]) if vertical else (lambda i: i["h"])
    ts = sorted(thick(i) for i in items)
    med_t = ts[len(ts) // 2]
    big = max(items, key=thick)
    t = big["text"].replace(" ", "")
    if thick(big) >= 1.8 * med_t and 2 <= len(t) <= 20:
        return {"articles": [{"title": t, "column_name": "", "author": "", "author_role": "", "is_ad": False}], "printed_page": ""}
    return {"articles": [], "printed_page": ""}


def toc(items, W, H, thread=False):
    """目錄頁 → entries：[{title, page, level}]。規則：依閱讀順序逐行；行尾的數字（含「……」「　」分隔）視為頁碼；縮排較深的行視為第二層。"""
    items = [i for i in items if i["score"] >= 0.5 and i["text"].strip() and not NOISE.match(i["text"].strip()) and _is_text(i["text"])]
    if not items:
        return {"entries": []}
    vertical = sum(1 for i in items if i["h"] > i["w"] * 1.2) > len(items) / 2
    spread = W > H * 1.1
    if thread and spread:  # 版心不是目錄內容
        items = [i for i in items if abs(i["x"] + i["w"] / 2 - W / 2) >= 0.05 * W]
    if vertical:
        items.sort(key=lambda i: (-(i["x"] + i["w"] / 2)))
        along = lambda i: i["y"]; thick = lambda i: i["w"]
    else:
        items.sort(key=lambda i: (round((i["y"] + i["h"] / 2) / max(8.0, i["h"] * 0.6)), i["x"]))
        along = lambda i: i["x"]; thick = lambda i: i["h"]
    base = sorted(along(i) for i in items)[len(items) // 4]  # 以第 25 百分位當基準，避免頁首零星小字把整頁都判成縮排
    med_t = sorted(thick(i) for i in items)[len(items) // 2]
    lead = r"[\s.．。·‧…‥・\-_—~～]"
    pat_ar = re.compile(r"^(.{2,}?)%s*?(\d{1,4})$" % lead)
    pat_cn = re.compile(r"^(.{2,}?)%s+([%s]{1,4})$" % (lead, CN))
    out = []
    for i in items:
        t = i["text"].replace(" ", "").strip()
        if len(t) < 2 or re.fullmatch(r"[0-9〇一二三四五六七八九十]+", t) or (len(t) <= 14 and re.search(r"(總目|目錄|目次)$", t)):
            continue
        page = ""
        m = pat_cn.match(t)
        if m:
            t, page = m.group(1), _to_arabic(m.group(2))
        else:
            m = pat_ar.match(t)
            if m and re.search(r"[.．。·‧…‥・\s]\d", i["text"]) or (m and not HEAD.match(t) and len(m.group(2)) >= 1 and re.search(r"[^\d第]\d{1,4}$", t)):
                t, page = m.group(1).rstrip(".．。·‧…‥・ -_—~～"), str(int(m.group(2)))
        level = 1 if (along(i) - base) > 1.2 * max(1.0, med_t) else 0
        out.append({"title": _fix_head(t), "page": page, "level": level})
    return {"entries": out[:200]}

