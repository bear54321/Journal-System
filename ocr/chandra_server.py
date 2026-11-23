#!/usr/bin/env python3
"""Chandra OCR 的 HTTP 服務：跑在有 GPU 的主機上，只聽 127.0.0.1，再由 SSH 隧道連回編目系統。

介面和 ocr/server.py 相容，所以編目系統只要把 OCR_LOCAL_URL 指到這個服務就能用「本機 OCR」引擎：
  POST /ocr       body = 圖片位元組   → {"text": "...", "items": [{"text","score","x","y","w","h"}]}
  POST /analyze   body = 圖片位元組   → {"articles": [...], "printed_page": "..."}（?thread=1 線裝書、?first=1 第一頁）
  POST /toc       body = 圖片位元組   → {"entries": [...]}（目錄頁）
  POST /blocks    body = 圖片位元組   → Chandra 原始區塊（標籤、座標、文字），除錯與評測用
  GET  /ping                          → ok
  GET  /info                          → 模型與 GPU 狀態
不支援 /chars（逐字座標，Chandra 只提供區塊座標）。

篇目、頁碼的判斷沿用 analyze_local.py 的規則（只用文字與位置）：Chandra 給的是「區塊」而不是「單行」，
所以結果可能比原本的 Tesseract 版粗或細，一律是草稿，要人工核對。

啟動（在主機上，用 Chandra 的 Python 環境）：
  ~/python_work/chandra-env/bin/python chandra_server.py --port 8766
選項：--idle-unload 分鐘（閒置多久就釋放 GPU，預設 10；0＝不釋放）、--lazy（第一次請求才載入模型）。
"""
import argparse
import gc
import io
import json
import os
import re
import sys
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlparse

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import analyze_local  # noqa: E402  只用到 re，不需要 cv2

MAX_BODY = 40 * 1024 * 1024
SKIP_LABELS = {'Image', 'Figure', 'Picture'}


def log(text):
    print(time.strftime('%H:%M:%S ') + text, flush=True)


def plain_text(content):
    from bs4 import BeautifulSoup
    soup = BeautifulSoup(content, 'html.parser')
    for node in soup.find_all(['script', 'style']):
        node.decompose()
    for node in soup.find_all('br'):
        node.replace_with('\n')
    for node in soup.find_all(['p', 'div', 'li', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre']):
        node.append('\n')
    return '\n'.join(line.rstrip() for line in soup.get_text().splitlines()).strip()


class Engine:
    """Chandra 模型：一次只處理一張；閒置一段時間後釋放 GPU，下次請求再載入。"""

    def __init__(self, idle_minutes):
        self.manager = None
        self.lock = threading.Lock()
        self.last_use = time.monotonic()
        self.idle_seconds = idle_minutes * 60
        self.loaded_seconds = None
        self.served = 0

    def _ensure(self):
        if self.manager is not None:
            return
        started = time.monotonic()
        log('載入 Chandra 模型…')
        from chandra.model import InferenceManager
        self.manager = InferenceManager(method='hf')
        self.loaded_seconds = round(time.monotonic() - started, 1)
        log(f'模型已載入（{self.loaded_seconds} 秒）')

    def preload(self):
        with self.lock:
            self._ensure()
            self.last_use = time.monotonic()

    def run(self, data):
        """回傳 (width, height, blocks, markdown, seconds)；座標是原圖像素。"""
        import torch
        from PIL import Image
        from chandra.input import load_file
        from chandra.model.schema import BatchInputItem

        with Image.open(io.BytesIO(data)) as probe:  # 和 work.py 一樣用原始尺寸換算座標
            fmt = (probe.format or 'JPEG').lower()
            width, height = probe.size
        suffix = '.png' if fmt == 'png' else '.jpg'
        started = time.monotonic()
        with tempfile.TemporaryDirectory() as folder:
            path = os.path.join(folder, 'page' + suffix)
            with open(path, 'wb') as stream:
                stream.write(data)
            images = load_file(path, config={'page_range': None})
            if not images:
                raise ValueError('讀不到圖片內容')
            with self.lock:
                self._ensure()
                with torch.inference_mode():
                    result = self.manager.generate([BatchInputItem(image=images[0], prompt_type='ocr_layout')])[0]
                self.last_use = time.monotonic()
                self.served += 1
            del images
        if result.error:
            raise ValueError('Chandra 回報辨識錯誤')
        _, _, mw, mh = result.page_box
        if min(mw, mh, width, height) <= 0:
            raise ValueError('頁面尺寸無效')
        blocks = []
        for index, chunk in enumerate(result.chunks, 1):
            x0, y0, x1, y1 = (float(v) for v in chunk['bbox'])
            x0, x1 = sorted((max(0.0, min(x0, mw)), max(0.0, min(x1, mw))))
            y0, y1 = sorted((max(0.0, min(y0, mh)), max(0.0, min(y1, mh))))
            blocks.append(dict(
                order=index, label=chunk['label'], text=plain_text(chunk['content']),
                bbox=[round(x0 * width / mw), round(y0 * height / mh), round(x1 * width / mw), round(y1 * height / mh)]))
        seconds = round(time.monotonic() - started, 2)
        log(f'辨識完成：{len(blocks)} 個區塊，{seconds} 秒')
        return width, height, blocks, result.markdown, seconds

    def unload_if_idle(self):
        if self.manager is None or self.idle_seconds <= 0:
            return
        if time.monotonic() - self.last_use < self.idle_seconds:
            return
        if not self.lock.acquire(blocking=False):
            return
        try:
            self.manager = None
            gc.collect()
            try:
                import torch
                if torch.cuda.is_available():
                    torch.cuda.empty_cache()
            except Exception:  # noqa: BLE001
                pass
            log('閒置太久，已釋放模型與 GPU 記憶體（下次請求會重新載入）')
        finally:
            self.lock.release()

    def info(self):
        data = dict(model_loaded=self.manager is not None, load_seconds=self.loaded_seconds,
                    served=self.served, idle_unload_minutes=self.idle_seconds / 60)
        try:
            import torch
            if torch.cuda.is_available():
                free, total = torch.cuda.mem_get_info()
                data['gpu'] = dict(name=torch.cuda.get_device_name(0), free_mb=free // 2**20, total_mb=total // 2**20)
        except Exception:  # noqa: BLE001
            pass
        return data


ENGINE = None


def to_items(blocks):
    """Chandra 區塊 → ocr/server.py 的文字框格式（x, y, w, h，原圖像素）。"""
    items = []
    for b in blocks:
        if b['label'] in SKIP_LABELS:
            continue
        text = b['text'].replace('\n', '').strip()
        if not text:
            continue
        x0, y0, x1, y1 = b['bbox']
        items.append({'text': text, 'score': 1.0, 'x': x0, 'y': y0, 'w': max(0, x1 - x0), 'h': max(0, y1 - y0)})
    return items


def do_ocr(data):
    _, _, blocks, _, _ = ENGINE.run(data)
    items = to_items(blocks)
    return {'text': ''.join(i['text'] for i in items), 'items': items}


def _clean(text):
    """去掉漢字之間的空白（Chandra 常把直排標題輸出成「女 婦 華 中」），英文單字間的空白保留。"""
    text = text.replace('\n', ' ').strip()
    return re.sub(r'(?<=[㐀-鿿])\s+(?=[㐀-鿿])', '', text)


def _cjk_ratio(text):
    text = text.replace(' ', '')
    return len(analyze_local.CJK.findall(text)) / len(text) if text else 0.0


def _overlap(a0, a1, b0, b1):
    span = min(a1 - a0, b1 - b0)
    return max(0, min(a1, b1) - max(a0, b0)) / span if span > 0 else 0.0


def _find_author(head, blocks):
    """標題附近的短文字區塊（2～12 字、幾乎都是漢字），且和標題同欄或同列：視為作者；「撰」「譯」等拆成角色。"""
    hx0, hy0, hx1, hy1 = head['bbox']
    reach = 3 * max(hx1 - hx0, hy1 - hy0, 1)
    best = None
    for b in blocks:
        if b is head or b['label'] != 'Text':
            continue
        t = _clean(b['text'])
        if not (2 <= len(t.replace(' ', '')) <= 12) or _cjk_ratio(t) < 0.8:
            continue
        x0, y0, x1, y1 = b['bbox']
        if _overlap(hx0, hx1, x0, x1) < 0.4 and _overlap(hy0, hy1, y0, y1) < 0.4:
            continue
        gap = max(0, max(x0 - hx1, hx0 - x1)) + max(0, max(y0 - hy1, hy0 - y1))
        if gap > reach:
            continue
        if best is None or gap < best[0]:
            best = (gap, t)
    if best is None:
        return '', ''
    t = best[1].replace(' ', '')
    m = analyze_local.ROLE.match(t)
    return (m.group(1), m.group(2)) if m else (t, '')


def labeled_articles(blocks):
    """用 Chandra 的「Section-Header」標籤當篇名（規則版抓不到時才用）。"""
    arts = []
    for b in blocks:
        if b['label'] != 'Section-Header':
            continue
        title = _clean(b['text'])
        if len(title) < 2 or len(title) > 60 or _cjk_ratio(title) < 0.5 or analyze_local.NUM_CN.match(title):
            continue
        author, role = _find_author(b, blocks)
        arts.append({'title': title, 'column_name': '', 'author': author, 'author_role': role, 'alts': [], 'diff': []})
    return arts


def labeled_page(blocks):
    """頁眉／頁腳區塊裡單獨的數字（國字或阿拉伯數字）當作印刷頁碼。"""
    for b in blocks:
        if b['label'] in ('Page-Header', 'Page-Footer'):
            page = analyze_local._to_arabic(b['text'].replace(' ', '').strip())
            if page:
                return page
    return ''


def do_analyze(data, thread, first):
    width, height, blocks, _, _ = ENGINE.run(data)
    res = analyze_local.analyze(to_items(blocks), width, height, thread, first)
    if not res.get('articles'):
        res['articles'] = labeled_articles(blocks)
    if not res.get('printed_page'):
        res['printed_page'] = labeled_page(blocks)
    for article in res.get('articles') or []:
        article.pop('raw', None)
        article.setdefault('alts', [])
        article.setdefault('diff', [])
    return res


def do_toc(data, thread):
    width, height, blocks, _, _ = ENGINE.run(data)
    return analyze_local.toc(to_items(blocks), width, height, thread)


def do_blocks(data):
    width, height, blocks, markdown, seconds = ENGINE.run(data)
    return {'width': width, 'height': height, 'seconds': seconds, 'blocks': blocks, 'markdown': markdown}


class Handler(BaseHTTPRequestHandler):
    def _send(self, code, body, ctype='application/json; charset=utf-8'):
        raw = body if isinstance(body, bytes) else body.encode('utf-8')
        self.send_response(code)
        self.send_header('Content-Type', ctype)
        self.send_header('Content-Length', str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def do_GET(self):
        path = urlparse(self.path).path
        if path == '/ping':
            return self._send(200, 'ok', 'text/plain')
        if path == '/info':
            return self._send(200, json.dumps(ENGINE.info(), ensure_ascii=False))
        self._send(404, json.dumps({'error': 'not found'}))

    def do_POST(self):
        url = urlparse(self.path)
        query = parse_qs(url.query)
        if url.path == '/chars':
            return self._send(501, json.dumps({'error': 'Chandra 服務不提供逐字座標'}, ensure_ascii=False))
        if url.path not in ('/ocr', '/analyze', '/toc', '/blocks'):
            return self._send(404, json.dumps({'error': 'not found'}))
        try:
            length = int(self.headers.get('Content-Length', '0'))
            if length <= 0 or length > MAX_BODY:
                raise ValueError('圖片大小不正確')
            data = self.rfile.read(length)
            thread = query.get('thread', ['0'])[0] == '1'
            first = query.get('first', ['0'])[0] == '1'
            if url.path == '/ocr':
                out = do_ocr(data)
            elif url.path == '/analyze':
                out = do_analyze(data, thread, first)
            elif url.path == '/toc':
                out = do_toc(data, thread)
            else:
                out = do_blocks(data)
            self._send(200, json.dumps(out, ensure_ascii=False))
        except Exception as exc:  # noqa: BLE001
            log(f'失敗：{url.path}：{exc}')
            self._send(500, json.dumps({'error': str(exc)}, ensure_ascii=False))

    def log_message(self, *args):
        pass


def main():
    global ENGINE
    parser = argparse.ArgumentParser(description='Chandra OCR HTTP 服務（只聽 127.0.0.1）')
    parser.add_argument('--port', type=int, default=8766)
    parser.add_argument('--idle-unload', type=float, default=10, help='閒置幾分鐘後釋放 GPU（0＝不釋放）')
    parser.add_argument('--lazy', action='store_true', help='不要啟動時載入模型，第一次請求才載入')
    args = parser.parse_args()
    ENGINE = Engine(args.idle_unload)
    if not args.lazy:
        ENGINE.preload()

    def watchdog():
        while True:
            time.sleep(30)
            ENGINE.unload_if_idle()

    threading.Thread(target=watchdog, daemon=True).start()
    server = ThreadingHTTPServer(('127.0.0.1', args.port), Handler)
    log(f'Chandra OCR 服務已啟動：http://127.0.0.1:{args.port}（Ctrl+C 停止）')
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        log('已停止')


if __name__ == '__main__':
    main()
