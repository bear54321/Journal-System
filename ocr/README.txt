本機 OCR（框選圖片文字用，不連網、不耗 API 額度）
====================================================
- 引擎：Tesseract 5（Google／開源，ocr/tesseract/，語言包：繁中、簡中、直排繁中、英文、俄文），隨附可攜式 Python，放在 ocr/python/。
  RapidOCR（PP-OCR，百度）已停用；只有啟動前設環境變數 OCR_ENGINE=rapidocr 才會載入，不建議使用。
- 啟動：start.bat 會自動一併啟動（視窗標題 Local OCR，最小化）；也可雙擊 ocr/start-ocr.bat。
- 停止：stop.bat，或關閉 Local OCR 視窗。
- 換電腦：整個資料夾（含 ocr/python）複製過去，雙擊 start.bat 即可，不需要另外安裝 Python。
- 如果複製時沒有帶 ocr/python（例如從 git 取得）：雙擊 ocr/install-ocr.bat，會下載約 400 MB。
- 服務只聽 127.0.0.1:8765，不對外開放。
- 欄位旁的彩色「AI」按鈕（框選圖片文字）一律只用本機 OCR，不呼叫任何 API；服務沒啟動時會顯示提示，不會改用 Gemini。

辨識模型（2026-11 起）
- 預設使用 ocr/models/ 裡的 PP-OCRv6 medium（偵測＋辨識＋字典 PP-OCRv6_medium_dict.txt，約 140 MB），比內建 small 準，尤其是小字的作者名；
  整頁約 11～18 秒（small 約 4～5 秒），框選一小塊文字則很快。
- 模型檔不在、載入失敗，或啟動前設定環境變數 OCR_MODEL=small，就自動退回內建 small，行為和以前一樣。
- 啟動時視窗會印出目前使用的是哪一個模型。
- 模型來源：PaddlePaddle 官方 HuggingFace（PP-OCRv6_medium_det_onnx、PP-OCRv6_medium_rec_onnx）；字典由 rec 的 inference.yml 抽出。
- 實測（兩頁期刊，方向性參考）：medium 與 small 都讀對「小說的統一性」「王集叢」「王均宇」；medium 把細小的作者名「格鍊」整段讀出，small 切成兩段；
  藝術字題名（「遙遠的愛」「砂粒」）兩者都讀不到。較舊的 v4 server 更差且慢 70 倍。
