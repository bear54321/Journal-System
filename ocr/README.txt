本機 OCR（框選圖片文字、本機 OCR 分析用，不連網、不耗 API 額度）
====================================================
- 引擎：Tesseract 5.4（Google／開源，ocr/tesseract/，語言包：繁中、簡中、直排繁中、英文、俄文、版面判斷 osd），
  搭配隨附的可攜式 Python（ocr/python/，只需要 numpy 和 opencv）。
- 啟動：start.bat 會自動一併啟動（視窗標題 Local OCR，最小化）；也可雙擊 ocr/start-ocr.bat。
- 停止：stop.bat，或關閉 Local OCR 視窗。
- 服務只聽 127.0.0.1:8765，不對外開放。
- 欄位旁的彩色「AI」按鈕（框選圖片文字）一律只用本機 OCR，不呼叫任何 API；服務沒啟動時會顯示提示，不會改用 Gemini。

換電腦
------------------------------------------------
- 最簡單：整個資料夾（含 ocr/python、ocr/tesseract）複製過去，雙擊 start.bat 即可，不需要另外安裝。
- 從 git 取得（沒有這兩個資料夾）：雙擊 ocr/install-ocr.bat。
  1. 下載可攜式 Python 與 numpy、opencv。
  2. Tesseract 程式要先備妥，二擇一：
     A. 從已經能用的電腦複製 ocr/tesseract 資料夾；
     B. 執行 UB Mannheim 的安裝程式（裝在預設位置 C:\Program Files\Tesseract-OCR，需要系統管理員權限），
        安裝程式網址會由 install-ocr.bat 顯示。裝好後再執行一次 install-ocr.bat，它會複製到 ocr/tesseract。
  3. 下載缺少的語言檔（tessdata_best 4.1.0，tesseract-ocr 官方 GitHub）。
  已經有的部分會保留，失敗了可以直接再執行一次。

RapidOCR（已停用）
------------------------------------------------
- RapidOCR（PP-OCR，百度）因資安／來源考量自 2026-11-12 起停用，install-ocr.bat 不再下載它和它的模型。
- ocr/models/ 裡的 PP-OCRv6 模型只有 RapidOCR 會用到，新電腦不需要。
- server.py 裡仍保留啟用方式（啟動前設環境變數 OCR_ENGINE=rapidocr），僅供對照，不建議使用；
  要用得自行安裝 rapidocr 和 onnxruntime。
