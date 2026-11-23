# Tesseract 5 辨識引擎（取代 RapidOCR；Tesseract 為 Google／開源社群，全程在本機執行）
# run(img_bgr, ...) 回傳和原本 RapidOCR 版相同格式的文字框：[{"text","score","x","y","w","h"}, ...]（每個框是一行文字）
import os
import re
import subprocess
import sys

import cv2

HERE = os.path.dirname(os.path.abspath(__file__))
TESS_DIR = os.path.join(HERE, "tesseract")
TESS = os.path.join(TESS_DIR, "tesseract.exe")
ENV = dict(os.environ, TESSDATA_PREFIX=os.path.join(TESS_DIR, "tessdata"))
NOWIN = getattr(subprocess, "CREATE_NO_WINDOW", 0)

# 依頁面文字（OSD 判斷）選語言組合；缺語言包時自動略過
# 拉丁字母頁也帶 rus：俄文刊的目錄頁多半是英文，只有刊名（或封面一角）是俄文，頁面整體會被判成拉丁字母
LANGS = {"Han": "chi_tra+eng", "Cyrillic": "rus+eng", "Latin": "rus+eng"}
DEFAULT = "chi_tra+eng"

_HAN = r"⺀-鿿豈-﫿　-〿＀-￯぀-ヿ"


def _have(lang):
    return all(os.path.isfile(os.path.join(TESS_DIR, "tessdata", p + ".traineddata")) for p in lang.split("+"))


def _call(png, args, timeout=240):
    r = subprocess.run([TESS, "stdin", "stdout"] + args, input=png, capture_output=True, env=ENV, timeout=timeout, creationflags=NOWIN)
    return r.stdout.decode("utf8", "replace"), r.stderr.decode("utf8", "replace")


def detect_script(png):
    """OSD 約 1 秒：回傳 Han／Latin／Cyrillic…；字太少等失敗時回 None。"""
    try:
        out, _ = _call(png, ["--psm", "0"], timeout=60)
    except Exception:  # noqa: BLE001
        return None
    m = re.search(r"^Script:\s*(\w+)", out, re.M)
    return m.group(1) if m else None


def _clean(words):
    """同一行的字詞合併：漢字之間不留空白（Tesseract 的中文模型會在字與字之間補空白），拉丁字詞之間留一個空白。"""
    out = ""
    for w in words:
        if out and not (re.search("[" + _HAN + "]$", out) or re.match("[" + _HAN + "]", w)):
            out += " "
        out += w
    return out


def _parse_tsv(tsv, scale):
    rows = {}
    for ln in tsv.splitlines()[1:]:
        p = ln.split("\t")
        if len(p) < 12 or p[0] != "5":
            continue
        txt = p[11].strip()
        if not txt:
            continue
        try:
            conf = float(p[10])
        except ValueError:
            continue
        if conf < 0:
            continue
        key = (p[2], p[3], p[4])
        rows.setdefault(key, []).append((int(p[6]) / scale, int(p[7]) / scale, int(p[8]) / scale, int(p[9]) / scale, conf, txt))
    items = []
    for ws in rows.values():
        ws.sort(key=lambda a: a[0])
        hs = sorted(a[3] for a in ws)
        hmed = hs[len(hs) // 2] or 1
        group = [ws[0]]
        groups = []
        for a in ws[1:]:
            prev = group[-1]
            if a[0] - (prev[0] + prev[2]) > 2.5 * hmed:  # 同一列但相隔很遠（兩欄）：分成兩個框
                groups.append(group)
                group = [a]
            else:
                group.append(a)
        groups.append(group)
        for g in groups:
            x0 = min(a[0] for a in g)
            y0 = min(a[1] for a in g)
            x1 = max(a[0] + a[2] for a in g)
            y1 = max(a[1] + a[3] for a in g)
            text = _clean([a[5] for a in g])
            if not text:
                continue
            items.append({"text": text, "score": round(sum(a[4] for a in g) / len(g) / 100.0, 3),
                          "x": float(x0), "y": float(y0), "w": float(x1 - x0), "h": float(y1 - y0)})
    items.sort(key=lambda i: (i["y"], i["x"]))
    return items


def run(img, lang=None, psm=None, vertical=False, single_line=False):
    """img：BGR 圖。lang 不指定就依頁面文字判斷。single_line：整張圖就是一行文字（只辨識、不偵測）。"""
    h, w = img.shape[:2]
    scale = 1.0
    if max(h, w) > 4500:  # 太大的圖縮小，避免耗時過久
        scale = 4500.0 / max(h, w)
        img = cv2.resize(img, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_AREA)
    ok, buf = cv2.imencode(".png", img)
    png = buf.tobytes()
    if vertical:
        lang, psm = "chi_tra_vert", psm or 5
    elif single_line:
        psm = psm or 7
    script = None
    if lang is None:
        script = detect_script(png)
        lang = LANGS.get(script or "", DEFAULT)
    if not _have(lang):
        lang = DEFAULT
    args = ["--psm", str(psm or 3), "tsv"]
    out, _ = _call(png, ["-l", lang] + args)
    items = _parse_tsv(out, scale)
    # 漢字頁：繁體、簡體各辨識一次，取「信心 × 字數」較高的（簡體刊物用繁體模型會讀成怪字）
    if script == "Han" and _have("chi_sim+eng") and not single_line:
        out2, _ = _call(png, ["-l", "chi_sim+eng"] + args)
        items2 = _parse_tsv(out2, scale)
        score = lambda its: sum(i["score"] * len(i["text"]) for i in its)  # noqa: E731
        if score(items2) > score(items):
            items = items2
            lang = "chi_sim+eng"
    # 超大的標題字（封面刊名常佔滿整個寬度）Tesseract 會整個略過：縮小到 1/3 再讀一次，補上原本沒讀到的框
    if not single_line and not vertical and max(img.shape[:2]) >= 1200:
        k = 0.33
        small = cv2.resize(img, (int(img.shape[1] * k), int(img.shape[0] * k)), interpolation=cv2.INTER_AREA)
        ok2, buf2 = cv2.imencode(".png", small)
        out3, _ = _call(buf2.tobytes(), ["-l", lang, "--psm", "11", "tsv"])  # psm 11（零散文字）才讀得到大標題
        for it in _parse_tsv(out3, scale * k):
            cx, cy = it["x"] + it["w"] / 2, it["y"] + it["h"] / 2
            if it["h"] < 40 or it["score"] < 0.6:  # 只補大字；小字縮小後讀不準
                continue
            if any(o["x"] - 5 <= cx <= o["x"] + o["w"] + 5 and o["y"] - 5 <= cy <= o["y"] + o["h"] + 5 for o in items):
                continue
            items.append(it)
        items.sort(key=lambda i: (i["y"], i["x"]))
    return items


def _call_raw(png, args, timeout=240):
    r = subprocess.run([TESS, "stdin", "stdout"] + args, input=png, capture_output=True, env=ENV, timeout=timeout, creationflags=NOWIN)
    return r.stdout


def _title_nums(title, key):
    m = re.search(r"(?:^|;)\s*" + key + r"\s+(-?\d+)\s+(-?\d+)\s+(-?\d+)\s+(-?\d+)", title or "")
    return [int(v) for v in m.groups()] if m else None


def run_chars(img, lang=None, psm=None, vertical=False):
    """逐字座標（沿用辦公室 ocr_char_gui.py 的做法：-c hocr_char_boxes=1，座標來自 Tesseract 的辨識定位，不是平均切割）。
    回傳 [{"text","x","y","w","h","chars":[{"c","x","y","w","h","conf"}, ...]}, ...]，每個元素是一行；座標是傳入圖片的像素，原點在左上角。
    和 run() 分開，不影響既有的文字框輸出；多花一次辨識時間，所以只在需要時呼叫。"""
    import xml.etree.ElementTree as ET
    h, w = img.shape[:2]
    scale = 1.0
    if max(h, w) > 4500:
        scale = 4500.0 / max(h, w)
        img = cv2.resize(img, (int(w * scale), int(h * scale)), interpolation=cv2.INTER_AREA)
    ok, buf = cv2.imencode(".png", img)
    png = buf.tobytes()
    if vertical:
        lang, psm = "chi_tra_vert", psm or 5
    if lang is None:
        lang = LANGS.get(detect_script(png) or "", DEFAULT)
    if not _have(lang):
        lang = DEFAULT
    raw = _call_raw(png, ["-l", lang, "--psm", str(psm or 3), "-c", "hocr_char_boxes=1", "hocr"])
    root = ET.fromstring(raw)
    local = lambda t: t.rsplit("}", 1)[-1]  # noqa: E731
    lines = []
    for node in root.iter():
        cls = node.attrib.get("class", "").split()
        if not ({"ocr_line", "ocr_header", "ocr_textfloat", "ocr_caption"} & set(cls)):
            continue
        chars = []
        for c in node.iter():
            if "ocrx_cinfo" not in c.attrib.get("class", "").split():
                continue
            t = "".join(c.itertext()).strip()
            bb = _title_nums(c.attrib.get("title", ""), "x_bboxes")
            if not t or not bb:
                continue
            cf = re.search(r"x_conf\s+([\d.]+)", c.attrib.get("title", ""))
            chars.append({"c": t, "x": bb[0] / scale, "y": bb[1] / scale, "w": (bb[2] - bb[0]) / scale, "h": (bb[3] - bb[1]) / scale,
                          "conf": round(float(cf.group(1)) / 100.0, 3) if cf else None})
        lb = _title_nums(node.attrib.get("title", ""), "bbox")
        if not chars or not lb:
            continue
        lx, ly, lw, lh = lb[0] / scale, lb[1] / scale, (lb[2] - lb[0]) / scale, (lb[3] - lb[1]) / scale
        # Tesseract 對某些頁面／psm（例如直排 psm 5）會回 x_bboxes 0 0 0 0 或寬度為 0 的框，
        # 所以逐框檢查：要有面積、而且落在所屬行框內（容許 8 像素）。不合格的框改成 null，不編造座標。
        tol = 8.0 / scale
        for c in chars:
            good = c["w"] > 0 and c["h"] > 0 and c["x"] >= lx - tol and c["y"] >= ly - tol \
                and c["x"] + c["w"] <= lx + lw + tol and c["y"] + c["h"] <= ly + lh + tol
            c["ok"] = good
            if not good:
                c["x"] = c["y"] = c["w"] = c["h"] = None
        lines.append({"text": "".join(c["c"] for c in chars), "x": lx, "y": ly, "w": lw, "h": lh,
                      "chars_ok": round(sum(1 for c in chars if c["ok"]) / len(chars), 3), "chars": chars})
    return lines


if __name__ == "__main__":  # 命令列測試：python tess_engine.py 圖檔
    im = cv2.imdecode(__import__("numpy").fromfile(sys.argv[1], dtype="uint8"), cv2.IMREAD_COLOR)
    for it in run(im):
        print(round(it["h"]), it["text"])
