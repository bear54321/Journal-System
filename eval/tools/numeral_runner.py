# 給 eval/tools/check-numerals.js 用：讀案例（JSON：{"page":["輸入",...]}），回傳 ocr/analyze_local.py 的 _to_arabic() 的結果。
# 只讀不改，不寫任何檔案。看不懂回傳空字串。
import json
import os
import sys

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "..", "ocr"))
sys.stdout.reconfigure(encoding="utf-8")
import analyze_local  # noqa: E402

with open(sys.argv[1], encoding="utf-8") as f:
    cases = json.load(f)
print(json.dumps({"page": [analyze_local._to_arabic(s) for s in cases.get("page", [])]}, ensure_ascii=False))
