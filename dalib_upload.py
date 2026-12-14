# -*- coding: utf-8 -*-
"""把編目 Excel 上傳到數位典藏整合平台後台（dalib.mh.sinica.edu.tw/backend/）。

取代手動流程：登入後台 → 文獻資料管理 → 期刊 → 上傳 → 選 xlsx、選狀態 → 送出。
後台沒有 API，這裡照瀏覽器送出的表單模擬（Django admin：csrf 代碼 + session cookie）。

用法（在 journal 資料夾執行；也可以直接雙擊 dalib_upload.bat）：
  ocr\\python\\python.exe dalib_upload.py excel\\海外黨務通訊v.18.xlsx               ← 預設「僅檢查」，不寫入
  ocr\\python\\python.exe dalib_upload.py excel\\海外黨務通訊v.18.xlsx --mode insert  ← 僅新增資源，不覆蓋已存在資源
  ocr\\python\\python.exe dalib_upload.py excel\\海外黨務通訊v.18.xlsx --mode update  ← 上傳並覆蓋已存在資源
  ocr\\python\\python.exe dalib_upload.py excel                                       ← 整個資料夾的 .xlsx 依序處理
  其他：--type journal|paper|gazztte|clip|book|archives（預設 journal）、--no-wait、--force

帳密：config.local.php 的 DALIB_USER / DALIB_PASS（不會提交）；沒有設定就在執行時詢問（密碼不顯示）。
只用 Python 標準函式庫，所以隨附的 ocr\\python 就能執行。
"""
import argparse
import getpass
import hashlib
import html
import http.cookiejar
import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
import xml.etree.ElementTree as ET
import zipfile

BASE = 'https://dalib.mh.sinica.edu.tw'
HERE = os.path.dirname(os.path.abspath(__file__))
RESULT_DIR = os.path.join(HERE, 'excel', '上傳結果')
TYPES = {'journal': '期刊', 'paper': '報紙', 'gazztte': '公報', 'clip': '剪報', 'book': '圖書', 'archives': '檔案'}
MODES = {'check': ('check_only', '僅檢查'),
         'insert': ('insert_only', '僅新增資源，不覆蓋已存在資源'),
         'update': ('update_insert', '上傳並覆蓋已存在資源')}
LOGIN_PAUSE = 1800
UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/157.0.0.0 Safari/537.36'

# Windows 主控台預設 cp950，印不出部分中文字（例如「彥」），改成 UTF-8 並把印不出的字換掉
for s in (sys.stdout, sys.stderr):
    try:
        s.reconfigure(encoding='utf-8', errors='replace')
    except Exception:
        pass


class UploadError(Exception):
    pass


class LoginRejected(UploadError):
    """帳密被後台拒絕（連線問題不算）。"""


# ---------- 帳密 ----------
def read_credentials(interactive=True):
    """從 config.local.php 讀 DALIB_USER / DALIB_PASS（和 PHP 端共用同一份私人設定）；沒有就詢問（網頁呼叫時不能詢問）。"""
    user = pw = ''
    cfg = os.path.join(HERE, 'config.local.php')
    if os.path.isfile(cfg):
        text = open(cfg, encoding='utf-8-sig').read()
        def get(name):
            # 只認行首的 define（被 // 註解掉的不算）
            m = re.search(r"^\s*define\(\s*['\"]%s['\"]\s*,\s*'((?:[^'\\]|\\.)*)'\s*\)" % name, text, re.M)
            return m.group(1).replace("\\'", "'").replace('\\\\', '\\') if m else ''
        user, pw = get('DALIB_USER'), get('DALIB_PASS')
    if (not user or not pw) and not interactive:
        raise UploadError('還沒設定後台帳密：請在 config.local.php 加上 DALIB_USER、DALIB_PASS（寫法見 config.local.example.php）')
    if not user:
        user = input('後台帳號：').strip()
    if not pw:
        pw = getpass.getpass('後台密碼（輸入時不會顯示）：')
    if not user or not pw:
        raise UploadError('沒有帳號或密碼')
    return user, pw


# ---------- Excel 欄位檢查（只讀第一列標題，不需要 openpyxl）----------
def excel_headers(path):
    ns = '{http://schemas.openxmlformats.org/spreadsheetml/2006/main}'
    try:
        z = zipfile.ZipFile(path)
    except zipfile.BadZipFile:
        raise UploadError('不是有效的 xlsx 檔：' + path)
    with z:
        shared = []
        if 'xl/sharedStrings.xml' in z.namelist():
            for si in ET.fromstring(z.read('xl/sharedStrings.xml')).findall(ns + 'si'):
                shared.append(''.join(t.text or '' for t in si.iter(ns + 't')))
        sheets = sorted(n for n in z.namelist() if re.match(r'xl/worksheets/sheet\d+\.xml$', n))
        if not sheets:
            raise UploadError('Excel 裡找不到工作表：' + path)
        root = ET.fromstring(z.read(sheets[0]))
        rows = root.iter(ns + 'row')
        first = next(rows, None)
        count = 1 + sum(1 for _ in rows)
        heads = []
        if first is not None:
            for c in first.findall(ns + 'c'):
                v = c.find(ns + 'v')
                val = v.text if v is not None else ''
                if c.get('t') == 's':
                    val = shared[int(val)]
                elif c.get('t') == 'inlineStr':
                    val = ''.join(t.text or '' for t in c.iter(ns + 't'))
                heads.append((val or '').strip())
        return heads, count - 1


# ---------- 後台連線 ----------
class Backend:
    def __init__(self):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    def csrf_cookie(self):
        for c in self.jar:
            if c.name == 'csrftoken':
                return c.value
        return ''

    def call(self, path, data=None, headers=None, timeout=60):
        url = path if path.startswith('http') else BASE + path
        h = {'User-Agent': UA, 'Referer': url}
        h.update(headers or {})
        req = urllib.request.Request(url, data=data, headers=h)
        try:
            with self.opener.open(req, timeout=timeout) as r:
                return r.read().decode('utf-8', 'replace'), r.geturl(), r.status
        except urllib.error.HTTPError as e:
            body = e.read().decode('utf-8', 'replace')
            return body, e.geturl(), e.code
        except urllib.error.URLError as e:
            raise UploadError('連不上後台：%s' % e.reason)

    @staticmethod
    def form_token(page):
        m = re.search(r'name="csrfmiddlewaretoken"\s+value="([^"]+)"', page)
        return m.group(1) if m else ''

    def login(self, user, pw):
        # 登入失敗後 30 分鐘內不再自動登入（網頁上按鈕可能被連按，帳密錯時很快會把帳號鎖住）；
        # 記在 data/dalib_login_fail.json，config.local.php 的帳密一改就立即解除，也可以直接刪掉這個檔案。
        flag = os.path.join(HERE, 'data', 'dalib_login_fail.json')
        sig = hashlib.sha256((user + '\0' + pw).encode()).hexdigest()
        try:
            last = json.load(open(flag, encoding='utf-8'))
        except Exception:
            last = {}
        until = int(last.get('time', 0)) + LOGIN_PAUSE
        if last.get('sig') == sig and time.time() < until:
            raise UploadError('上次登入後台失敗，為避免帳號被鎖，暫停自動登入到 %s（改過帳密會立即解除）'
                              % time.strftime('%H:%M', time.localtime(until)))
        try:
            self._login(user, pw)
        except LoginRejected:
            try:
                os.makedirs(os.path.dirname(flag), exist_ok=True)
                json.dump({'sig': sig, 'time': int(time.time())}, open(flag, 'w', encoding='utf-8'))
            except OSError:
                pass
            raise
        if os.path.isfile(flag):
            try:
                os.remove(flag)
            except OSError:
                pass

    def _login(self, user, pw):
        page, url, _ = self.call('/backend/login/?next=/backend/')
        token = self.form_token(page)
        if not token:
            raise UploadError('讀不到登入頁（網址或網站可能改了）')
        data = urllib.parse.urlencode({'csrfmiddlewaretoken': token, 'username': user,
                                       'password': pw, 'next': '/backend/'}).encode()
        page, url, status = self.call('/backend/login/?next=/backend/', data,
                                      {'Content-Type': 'application/x-www-form-urlencoded'})
        if '/login/' in url or 'id="login-form"' in page:
            # 不自動重試：連續失敗可能讓帳號被鎖
            raise LoginRejected('登入失敗，請確認帳號密碼（不要連續重試，以免帳號被鎖）')

    def import_page(self, typ):
        page, url, status = self.call('/backend/da/%s/import/' % typ)
        if status != 200 or '/login/' in url:
            raise UploadError('打不開%s上傳頁（HTTP %s）' % (TYPES[typ], status))
        token = self.form_token(page)
        m = re.search(r'<code>(.*?)</code>', page, re.S)
        required = [s.strip() for s in html.unescape(m.group(1)).split(',')] if m else []
        return token, required

    def upload(self, typ, token, path, action):
        boundary = '----dalib' + uuid.uuid4().hex
        name = os.path.basename(path)
        parts = []
        for k, v in (('csrfmiddlewaretoken', token), ('input_format', 'xlsx'), ('input_action', action)):
            parts.append(('--%s\r\nContent-Disposition: form-data; name="%s"\r\n\r\n%s\r\n' % (boundary, k, v)).encode())
        # 檔名直接放 UTF-8（和 Chrome 送出的一樣）
        parts.append(('--%s\r\nContent-Disposition: form-data; name="import_file"; filename="%s"\r\n'
                      'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet\r\n\r\n'
                      % (boundary, name.replace('"', '%22'))).encode('utf-8'))
        parts.append(open(path, 'rb').read())
        parts.append(('\r\n--%s--\r\n' % boundary).encode())
        body = b''.join(parts)
        return self.call('/backend/da/%s/import/' % typ, body,
                         {'Content-Type': 'multipart/form-data; boundary=' + boundary,
                          'X-CSRFToken': self.csrf_cookie(),
                          'Origin': BASE}, timeout=900)

    def history(self, typ):
        """上傳歷史紀錄第一頁：[(id, 執行者, 狀態, 上傳時間, 完成時間, 檔案)]"""
        page, _, _ = self.call('/backend/da/%simporthistory/' % typ)
        rows = []
        for tr in re.findall(r'<tr[^>]*>(.*?)</tr>', page, re.S):
            m = re.search(r'importhistory/(\d+)/change/">([^<]*)</a>', tr)
            if not m:
                continue
            cell = lambda cls: html.unescape(re.sub(r'<[^>]+>', '', (re.search(r'class="field-%s[^"]*">(.*?)</t[dh]>' % cls, tr, re.S) or [None, ''])[1])).strip()
            rows.append((int(m.group(1)), m.group(2), cell('import_status'), cell('created'), cell('finishtime'), cell('import_ful')))
        return rows


# ---------- 結果解析 ----------
def page_messages(page):
    """取出 Django 的訊息與錯誤列表，以及結果表格的文字。"""
    out = []
    for cls in ('messagelist', 'errorlist', 'errornote'):
        for block in re.findall(r'<(?:ul|p|div)[^>]*class="[^"]*%s[^"]*"[^>]*>(.*?)</(?:ul|p|div)>' % cls, page, re.S):
            for li in re.findall(r'<li[^>]*>(.*?)</li>', block, re.S) or [block]:
                t = html.unescape(re.sub(r'<[^>]+>', ' ', li))
                t = re.sub(r'\s+', ' ', t).strip()
                if t:
                    out.append(t)
    return out


def save_result(name, page):
    os.makedirs(RESULT_DIR, exist_ok=True)
    p = os.path.join(RESULT_DIR, '%s_%s.html' % (os.path.splitext(name)[0], time.strftime('%Y%m%d-%H%M%S')))
    # 補上 <base>，用瀏覽器打開時樣式與連結才正常
    page = page.replace('<head>', '<head><base href="%s/">' % BASE, 1)
    open(p, 'w', encoding='utf-8').write(page)
    return p


def same_file(hist_name, name):
    """後台遇到同名檔會加 _XXXXXXX 後綴，比對時忽略它。"""
    base = os.path.basename(hist_name)
    stem, ext = os.path.splitext(name)
    return base == name or re.fullmatch(re.escape(stem) + r'_[A-Za-z0-9]{7}' + re.escape(ext), base) is not None


# ---------- 主流程 ----------
def process(be, typ, path, mode, wait, force):
    """處理一個檔案，回傳結果 dict（ok、status、history_id、history_url、messages、saved、rows）。"""
    name = os.path.basename(path)
    action, label = MODES[mode]
    res = {'file': name, 'mode': mode, 'ok': False, 'status': '', 'history_id': None, 'history_url': '',
           'messages': [], 'saved': '', 'rows': None, 'time': time.strftime('%Y-%m-%d %H:%M:%S')}
    print('\n=== %s（%s，%s）' % (name, TYPES[typ], label))

    token, required = be.import_page(typ)
    heads, nrows = excel_headers(path)
    res['rows'] = nrows
    print('資料列：%d 筆' % nrows)
    if required:
        missing = [h for h in required if h not in heads]
        extra = [h for h in heads if h and h not in required]
        if missing:
            raise UploadError('Excel 缺少後台要求的欄位：' + '、'.join(missing))
        if extra:
            print('注意：Excel 有後台清單以外的欄位（後台應該會忽略）：' + '、'.join(extra))

    if mode != 'check':
        done = [h for h in be.history(typ) if same_file(h[5], name) and h[2].startswith('上傳成功')]
        if done and not force:
            h = done[0]
            raise UploadError('這個檔案 %s 已由 %s 上傳成功過（%s）。確定要再傳一次請勾選「允許重複上傳」（指令加 --force）'
                              % (h[3], h[1], h[2]))

    t0 = time.time()
    page, url, status = be.upload(typ, token, path, action)
    saved = save_result(name, page)
    msgs = page_messages(page)
    res['messages'], res['saved'] = msgs, os.path.relpath(saved, HERE)
    print('伺服器回應：HTTP %s，%.0f 秒' % (status, time.time() - t0))
    for m in msgs:
        print('  ・' + m)
    print('完整回應已存成：' + saved)
    if status >= 400:
        raise UploadError('後台回應錯誤（HTTP %s），完整回應存在 %s' % (status, res['saved']))

    # 送出後回應的是進度頁：它輪詢 /ajax/get_progress/，跑到 100 再轉到 import/?historyid=N 顯示結果表
    m = re.search(r'historyid=(\d+)', page)
    if not m:
        raise UploadError('後台沒有回傳上傳紀錄編號，完整回應存在 %s' % res['saved'])
    hid = int(m.group(1))
    res['history_id'] = hid
    res['history_url'] = '%s/backend/da/%s/import/?historyid=%d' % (BASE, typ, hid)
    deadline = time.time() + (1800 if wait else 0)
    while time.time() < deadline:
        body, _, st = be.call('/ajax/get_progress/?cache=%d' % int(time.time() * 1000),
                              headers={'Accept': 'application/json'})
        try:
            prog = json.loads(body)
        except ValueError:
            prog = {}
        if st != 200 or prog.get('status') == 'error' or float(prog.get('state') or 0) >= 100:
            break
        print('  處理中 %s%%' % prog.get('state', '?'))
        time.sleep(2)

    page, _, _ = be.call('/backend/da/%s/import/?historyid=%d' % (typ, hid))
    found = parse_result(page)
    if not found['status']:
        # 正式上傳成功後，結果頁會直接轉到期刊清單，讀不到狀態：改看上傳歷史紀錄裡這一筆的狀態
        for row in be.history(typ):
            if row[0] == hid:
                found['status'] = row[2]
                break
    res['status'], res['errors'], res['error_rows'] = found['status'], found['errors'], found['error_rows']
    print('上傳紀錄 #%d：%s' % (hid, found['status'] or '（讀不到狀態）'))
    print('  共 %d 列，有錯誤的 %d 列' % (found['rows'], found['error_rows']))
    for e in found['errors'][:20]:
        print('  ・%s：%s（%d 列，例如系統編號 %s）' % (e['field'], e['reason'], e['count'], '、'.join(e['ids'][:3])))
    print('  ' + res['history_url'])
    res['ok'] = bool(found['status']) and '失敗' not in found['status'] and '上傳中' not in found['status'] \
        and found['error_rows'] == 0
    return res


def parse_result(page):
    """解析 import/?historyid=N 的結果頁：<h2> 狀態 + #import-preview 表（第 1 欄錯誤欄位、第 2 欄錯誤原因、第 3 欄系統編號）。"""
    text = lambda x: re.sub(r'\s+', ' ', html.unescape(re.sub(r'<br\s*/?>', '\n', re.sub(r'<(?!br)[^>]+>', '', x)))).strip()
    heads = [text(h) for h in re.findall(r'<h2[^>]*>(.*?)</h2>', page, re.S)]
    # 第一個 <h2> 是頁名「DA -- JOURNAL上傳」，第二個才是狀態（例如「已完成，僅檢查。」）
    status = heads[1] if len(heads) > 1 else ''
    rows, groups, bad = 0, {}, 0
    t = re.search(r'<table[^>]*id="import-preview".*?</table>', page, re.S)
    if t:
        # 後台把資料列也放在 <thead> 裡，所以不分 thead/tbody，只認有 <td> 的列（標題列是 <th>）
        for tr in re.findall(r'<tr[^>]*>(.*?)</tr>', t.group(0), re.S):
            tds = re.findall(r'<td[^>]*>(.*?)</td>', tr, re.S)
            if len(tds) < 3:
                continue
            rows += 1
            # 一列有好幾個問題（例如好幾張影像都不存在）時原因以 <br> 分隔，重複的只留一個
            parts = [text(x) for x in re.split(r'<br\s*/?>', tds[1])]
            field, reason, sid = text(tds[0]), '；'.join(dict.fromkeys(x for x in parts if x)), text(tds[2])
            if not field and not reason:
                continue
            bad += 1
            g = groups.setdefault((field, reason), {'field': field, 'reason': reason, 'count': 0, 'ids': []})
            g['count'] += 1
            if len(g['ids']) < 10:
                g['ids'].append(sid)
    errs = sorted(groups.values(), key=lambda g: -g['count'])
    return {'status': status, 'rows': rows, 'error_rows': bad, 'errors': errs}


def main():
    ap = argparse.ArgumentParser(description='把編目 Excel 上傳到數位典藏整合平台後台')
    ap.add_argument('files', nargs='*', help='xlsx 檔或資料夾（資料夾會處理裡面所有 .xlsx）')
    ap.add_argument('--type', choices=TYPES, default='journal', help='資料類型（預設 journal＝期刊）')
    ap.add_argument('--mode', choices=MODES, default='check',
                    help='check＝僅檢查（預設）、insert＝僅新增、update＝上傳並覆蓋')
    ap.add_argument('--no-wait', action='store_true', help='送出後不等待後台處理完成')
    ap.add_argument('--force', action='store_true', help='同名檔案已上傳成功過也照樣上傳')
    ap.add_argument('--yes', action='store_true', help='正式上傳前不再詢問')
    ap.add_argument('--json', action='store_true',
                    help='給網頁（dalibUpload.php）呼叫用：不詢問任何事，檔名從標準輸入讀（JSON 陣列），最後一行印出 @@RESULT {...}')
    a = ap.parse_args()
    files = list(a.files)
    if a.json:
        # 檔名走標準輸入（UTF-8 JSON），避開 Windows 命令列的中文編碼問題
        try:
            files += json.loads(sys.stdin.buffer.read().decode('utf-8') or '[]')
        except ValueError:
            pass

    results = []
    def finish(code, error=''):
        if a.json:
            print('@@RESULT ' + json.dumps({'ok': code == 0, 'error': error, 'results': results}, ensure_ascii=False))
        return code

    paths = []
    for f in files:
        if os.path.isdir(f):
            paths += sorted(os.path.join(f, n) for n in os.listdir(f)
                            if n.lower().endswith('.xlsx') and not n.startswith('~$'))
        elif os.path.isfile(f):
            paths.append(f)
        else:
            print('找不到：' + f)
            return finish(2, '找不到檔案：' + os.path.basename(f))
    if not paths:
        print('沒有可上傳的 .xlsx 檔')
        return finish(2, '沒有可上傳的 .xlsx 檔')

    if a.mode != 'check' and not a.yes and not a.json:
        print('即將以「%s」上傳到正式後台（%s）：' % (MODES[a.mode][1], TYPES[a.type]))
        for p in paths:
            print('  ' + os.path.basename(p))
        if input('確定送出？輸入 y 繼續：').strip().lower() != 'y':
            print('已取消')
            return 1

    try:
        be = Backend()
        be.login(*read_credentials(interactive=not a.json))
        print('已登入後台')
    except UploadError as e:
        print('錯誤：%s' % e)
        return finish(1, str(e))

    for p in paths:
        try:
            results.append(process(be, a.type, p, a.mode, not a.no_wait, a.force))
        except UploadError as e:
            print('錯誤：%s' % e)
            results.append({'file': os.path.basename(p), 'mode': a.mode, 'ok': False, 'status': '', 'error': str(e),
                            'time': time.strftime('%Y-%m-%d %H:%M:%S')})
    ok = sum(1 for r in results if r.get('ok'))
    print('\n完成：%d / %d 個檔案沒有問題' % (ok, len(paths)))
    return finish(0 if ok == len(paths) else 1)


if __name__ == '__main__':
    sys.exit(main())
