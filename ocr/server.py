# 本機 OCR 服務（RapidOCR + PP-OCR 模型，全部在本機執行，不連網、不耗 API 額度）
#   POST /ocr   body = 圖片位元組（JPEG/PNG）  → {"text": "...", "items": [{"text":..., "score":..., "box":[x,y,w,h]}]}
#   POST /chars[?thread=1] body = 圖片位元組   → {"lines": [{"text","x","y","w","h","chars":[{"c","x","y","w","h","conf"}]}]}（逐字座標，原圖像素）
#   GET  /ping                                 → ok
# 只監聽 127.0.0.1。由 start.bat 啟動，也可雙擊 ocr\啟動OCR.bat。
import json
import re
import os
import sys
import threading
from urllib.parse import urlparse, parse_qs
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import cv2
import numpy as np

os.environ.setdefault("PYTHONIOENCODING", "utf-8")
PORT = int(os.environ.get("OCR_PORT", sys.argv[1] if len(sys.argv) > 1 else "8765"))

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))  # 內嵌版 Python 預設不會把腳本所在資料夾放進模組搜尋路徑
import analyze_local  # noqa: E402
import tess_engine  # noqa: E402

# 辨識引擎：預設用 Tesseract（ocr/tesseract/，Google／開源，全程本機）。RapidOCR（PP-OCR，百度）已停用；
# 只有設環境變數 OCR_ENGINE=rapidocr 才會載入（保留作對照用，不建議使用）。
USE_RAPID = os.environ.get("OCR_ENGINE", "tesseract").lower() == "rapidocr"
if USE_RAPID:
    from rapidocr import RapidOCR, OCRVersion  # noqa: E402

# 偵測／辨識模型：優先用 ocr/models/ 裡的 PP-OCRv6 medium（比內建的 small 準，尤其是小字的作者名；每頁約 13～18 秒，框選一小塊則很快）。
# 檔案不在、載入失敗，或設環境變數 OCR_MODEL=small，就退回 RapidOCR 內建的 small（行為和以前完全一樣）。
MODELS = os.path.join(os.path.dirname(os.path.abspath(__file__)), "models")


def make_engine():
    if not USE_RAPID:
        print("OCR 引擎：Tesseract（RapidOCR 已停用）", flush=True)
        return None
    det, rec, dic = (os.path.join(MODELS, "PP-OCRv6_medium_" + n) for n in ("det.onnx", "rec.onnx", "dict.txt"))
    if os.environ.get("OCR_MODEL", "medium").lower() != "small" and all(os.path.isfile(p) for p in (det, rec, dic)):
        try:
            eng = RapidOCR(params={"Det.model_path": det, "Det.ocr_version": OCRVersion.PPOCRV6,
                                   "Rec.model_path": rec, "Rec.rec_keys_path": dic, "Rec.ocr_version": OCRVersion.PPOCRV6})
            print("OCR 模型：PP-OCRv6 medium", flush=True)
            return eng
        except Exception as e:  # noqa: BLE001
            print("PP-OCRv6 medium 載入失敗，改用內建 small：%s" % e, flush=True)
    print("OCR 模型：PP-OCRv6 small（內建）", flush=True)
    return RapidOCR()


ENGINE = make_engine()
LOCK = threading.Lock()  # onnxruntime session 一次只處理一張，簡單且穩


def run_engine(img, **kw):
    # RapidOCR 會記住上一次呼叫的 use_det／use_rec 設定，所以每次都明確指定，避免「只辨識不偵測」的呼叫影響後面的整頁辨識
    if not USE_RAPID:
        vertical = kw.pop("vertical", False)
        with LOCK:
            return tess_engine.run(img, vertical=vertical, single_line=(kw.get("use_det") is False))
    kw.pop("vertical", None)
    kw.setdefault("use_det", True)
    kw.setdefault("use_cls", True)
    kw.setdefault("use_rec", True)
    with LOCK:
        r = ENGINE(img, **kw)
    boxes = getattr(r, 'boxes', None)  # 只做辨識（不偵測）時沒有 boxes
    txts = getattr(r, 'txts', None)
    scores = getattr(r, 'scores', None)
    txts = [] if txts is None else list(txts)
    boxes = [[[0, 0]]] * len(txts) if boxes is None else list(boxes)
    scores = [1.0] * len(txts) if scores is None else list(scores)
    items = []
    for b, t, s in zip(boxes, txts, scores):
        xs = [float(p[0]) for p in b]
        ys = [float(p[1]) for p in b]
        items.append({"text": t, "score": round(float(s), 3), "x": min(xs), "y": min(ys), "w": max(xs) - min(xs), "h": max(ys) - min(ys)})
    return items


def prepare(img):
    """裁得很緊的小圖：補白邊讓偵測抓得到；太小的放大。"""
    h, w = img.shape[:2]
    k = 1.0
    if max(h, w) < 400:
        k = 400.0 / max(h, w)
    if k != 1.0:
        img = cv2.resize(img, (int(w * k), int(h * k)), interpolation=cv2.INTER_CUBIC)
    pad = 24
    img = cv2.copyMakeBorder(img, pad, pad, pad, pad, cv2.BORDER_CONSTANT, value=(255, 255, 255))
    return img


def join_reading_order(items):
    """直排（欄由右到左、字由上到下）或橫排（列由上到下），依多數文字框的形狀判斷。"""
    if not items:
        return ""
    vertical = sum(1 for i in items if i["h"] > i["w"] * 1.2) > len(items) / 2
    if vertical:
        items = sorted(items, key=lambda i: -(i["x"] + i["w"] / 2))
    else:
        items = sorted(items, key=lambda i: (round((i["y"] + i["h"] / 2) / max(8.0, i["h"] * 0.6)), i["x"]))
    if vertical:
        return "".join(i["text"] for i in items)
    # 橫排：相鄰兩個文字框都是英文字母時補一個空白（「The China Review」「An Interdisciplinary…」不要黏成一個字）
    out = ""
    for i in items:
        t = i["text"]
        if out and re.search(r"[A-Za-z.,;:)]$", out) and re.match(r"[A-Za-z(]", t) and (out[-1].isalpha() or t[0].isalpha()):
            out += " "
        out += t
    return out


def cells_fallback(img):
    """偵測不到時：細長的直排單欄，切成一格一字再各自辨識。"""
    h, w = img.shape[:2]
    if h > w * 1.4:
        n = max(1, round(h / w))
        out = []
        for k in range(n):
            cell = img[int(k * h / n): int((k + 1) * h / n), :]
            cell = cv2.copyMakeBorder(cell, 12, 12, 12, 12, cv2.BORDER_CONSTANT, value=(255, 255, 255))
            its = run_engine(cell, use_det=False, use_cls=False, use_rec=True)
            out.append("".join(i["text"] for i in its))
        return "".join(out)
    its = run_engine(img, use_det=False, use_cls=False, use_rec=True)
    return "".join(i["text"] for i in its)


def ocr_bytes(data):
    arr = np.frombuffer(data, dtype=np.uint8)
    img = cv2.imdecode(arr, cv2.IMREAD_COLOR)
    if img is None:
        raise ValueError("無法解讀圖片")
    img = prepare(img)
    items = run_engine(img)
    text = join_reading_order(items)
    if not text:
        text = cells_fallback(img)
    return text, items


def second_opinion(img, items, raw_title):
    """把題名那一欄裁出來、放大後重新辨識一次，當作「第二意見」；和第一次不同的字就是有疑問的字。"""
    key = raw_title.replace(" ", "")
    for i in items:
        if i["text"].replace(" ", "") == key:
            x, y, w, h = int(i["x"]), int(i["y"]), int(i["w"]), int(i["h"])
            pad = int(0.18 * min(w, h)) + 6
            H, W = img.shape[:2]
            crop = img[max(0, y - pad): min(H, y + h + pad), max(0, x - pad): min(W, x + w + pad)]
            if crop.size == 0:
                return ""
            its = run_engine(prepare(crop))
            return join_reading_order(its)
    return ""


def build_candidates(img, items, res):
    """題名候選：整句（校正後／原始辨識／第二意見）＋ 逐字有疑問的位置。"""
    arts = res.get("articles") or []
    for a in arts:
        raw = a.pop("raw", None)
        a.setdefault("alts", [])
        a.setdefault("diff", [])
        if a is not arts[0]:
            continue
        title = a["title"]
        second = ""
        try:
            second = second_opinion(img, items, raw or title)
        except Exception:  # noqa: BLE001
            pass
        norm = lambda t: t.replace(" ", "")  # noqa: E731
        alts = []
        for t in (raw, second):
            if t and norm(t) != norm(title) and all(norm(t) != norm(x) for x in alts) and analyze_local._is_text(t) and len(t) <= 60:
                alts.append(t)
        a["alts"] = alts
        if " " not in title:
            same = [title] + [t for t in alts if len(t) == len(title)]
            diff = []
            for pos in range(len(title)):
                chars = []
                for t in same:
                    if t[pos] not in chars:
                        chars.append(t[pos])
                if len(chars) > 1:
                    diff.append({"i": pos, "chars": chars})
            a["diff"] = diff[:8]
    return res


def analyze_bytes(data, thread, first=False):
    """整頁分析：OCR 後用規則推測篇目與頁碼（粗略，結果需人工核對）。"""
    img = cv2.imdecode(np.frombuffer(data, dtype=np.uint8), cv2.IMREAD_COLOR)
    if img is None:
        raise ValueError("無法解讀圖片")
    h, w = img.shape[:2]
    k = min(1.0, 3200.0 / max(h, w))
    if k < 1.0:
        img = cv2.resize(img, (int(w * k), int(h * k)), interpolation=cv2.INTER_AREA)
        h, w = img.shape[:2]
    items = run_engine(img, vertical=thread)
    res = analyze_local.analyze(items, w, h, thread, first)
    res = build_candidates(img, items, res)
    if thread and not res.get("printed_page"):
        # 線裝書：版心上的葉次很小，一般文字偵測常漏掉，另外用版面位置去找
        try:
            res["printed_page"] = analyze_local.leaf_number(img, items, lambda c: [i["text"] for i in run_engine(c, use_det=False, use_cls=False, use_rec=True)])
        except Exception:  # noqa: BLE001
            pass
    return res


def toc_bytes(data, thread):
    """目錄頁：把每一行目錄文字轉成「題名＋頁碼＋層級」（粗略，需人工核對）。"""
    img = cv2.imdecode(np.frombuffer(data, dtype=np.uint8), cv2.IMREAD_COLOR)
    if img is None:
        raise ValueError("無法解讀圖片")
    h, w = img.shape[:2]
    k = min(1.0, 3200.0 / max(h, w))
    if k < 1.0:
        img = cv2.resize(img, (int(w * k), int(h * k)), interpolation=cv2.INTER_AREA)
        h, w = img.shape[:2]
    return analyze_local.toc(run_engine(img, vertical=thread), w, h, thread)


def chars_bytes(data, vertical=False):
    """逐字座標：{"lines":[{"text","x","y","w","h","chars":[{"c","x","y","w","h","conf"}]}]}，座標是原圖像素。
    不縮放、不補白邊，所以座標可以直接對回原圖（/ocr 的 prepare() 會補白邊，座標會位移）。"""
    img = cv2.imdecode(np.frombuffer(data, dtype=np.uint8), cv2.IMREAD_COLOR)
    if img is None:
        raise ValueError("無法解讀圖片")
    with LOCK:
        lines = tess_engine.run_chars(img, vertical=vertical)
    total = sum(len(l["chars"]) for l in lines)
    good = sum(1 for l in lines for c in l["chars"] if c["ok"])
    # valid_ratio：有效字框佔比。Tesseract 在部分頁面會回 0 寬度的框（已標成 ok=false、座標 null），呼叫端應先看這個值
    return {"lines": lines, "width": img.shape[1], "height": img.shape[0],
            "valid_ratio": round(good / total, 3) if total else 0.0}


class Handler(BaseHTTPRequestHandler):
    def _send(self, code, body, ctype="application/json; charset=utf-8"):
        raw = body if isinstance(body, bytes) else body.encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def do_GET(self):
        if self.path.startswith("/ping"):
            return self._send(200, "ok", "text/plain")
        self._send(404, json.dumps({"error": "not found"}))

    def do_POST(self):
        u = urlparse(self.path)
        if u.path not in ("/ocr", "/analyze", "/toc", "/chars"):
            return self._send(404, json.dumps({"error": "not found"}))
        try:
            n = int(self.headers.get("Content-Length", "0"))
            if n <= 0 or n > 40 * 1024 * 1024:
                raise ValueError("圖片大小不正確")
            data = self.rfile.read(n)
            if u.path == "/chars":
                vertical = parse_qs(u.query).get("thread", parse_qs(u.query).get("vertical", ["0"]))[0] == "1"
                self._send(200, json.dumps(chars_bytes(data, vertical), ensure_ascii=False))
            elif u.path == "/toc":
                thread = parse_qs(u.query).get("thread", ["0"])[0] == "1"
                self._send(200, json.dumps(toc_bytes(data, thread), ensure_ascii=False))
            elif u.path == "/analyze":
                thread = parse_qs(u.query).get("thread", ["0"])[0] == "1"
                first = parse_qs(u.query).get("first", ["0"])[0] == "1"
                self._send(200, json.dumps(analyze_bytes(data, thread, first), ensure_ascii=False))
            else:
                text, items = ocr_bytes(data)
                self._send(200, json.dumps({"text": text, "items": items}, ensure_ascii=False))
        except Exception as e:  # noqa: BLE001
            self._send(500, json.dumps({"error": str(e)}, ensure_ascii=False))

    def log_message(self, *a):  # 安靜
        pass


if __name__ == "__main__":
    ThreadingHTTPServer.allow_reuse_address = False  # Windows 上若允許重複綁定，會同時有兩個服務搶同一個連接埠
    try:
        srv = ThreadingHTTPServer(("127.0.0.1", PORT), Handler)
    except OSError:
        print("本機 OCR 服務已經在執行（連接埠 %d 已被使用），不需要重複啟動。" % PORT, flush=True)
        sys.exit(0)
    print("本機 OCR 服務已啟動：http://127.0.0.1:%d（關閉這個視窗即停止）" % PORT, flush=True)
    srv.serve_forever()
