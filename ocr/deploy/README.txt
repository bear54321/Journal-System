Chandra OCR 自動化設定
======================
目標：之後只要雙擊 journal\start.bat，期刊系統就會自動開 SSH 隧道連到 GPU 主機；主機端的 Chandra 服務由 systemd 常駐，不用手動啟動、不用輸入密碼。

【一鍵設定（建議）】
1. 先確認主機擁有者（h1201）同意：會在他的帳號加入一把受限金鑰、安裝一個 systemd 使用者服務（不需要 sudo）。
2. 雙擊 journal\ocr\setup-chandra-auto.bat，依畫面操作：
   - 問「要繼續嗎？」輸入 y
   - 會問兩次 h1201 的密碼（上傳一次、安裝一次），請自己輸入
   - 最後會自動用金鑰開測試隧道，看到「服務回應正常（ping = ok）」就完成
3. 確認 journal\config.local.php 有這兩行：
     define('OCR_LOCAL_URL', 'http://127.0.0.1:8766');
     define('OCR_LOCAL_LABEL', 'Chandra OCR（地端 GPU）');
4. 之後使用：雙擊 journal\start.bat。它偵測到 %USERPROFILE%\.ssh\id_ed25519_chandra 就會在背景自動開隧道（斷線自動重連）；stop.bat 會一併關閉。

【設定做了什麼】
Windows 端：
  - 產生隧道專用金鑰 %USERPROFILE%\.ssh\id_ed25519_chandra（沒有密碼短語，檔案只放在這台電腦，不要分享）
主機端（h1201 的家目錄，不需要 sudo）：
  - ~/python_work/journal_test/ 放入 chandra_server.py、analyze_local.py 等
  - ~/.ssh/authorized_keys 加一行：restrict,port-forwarding,permitopen="127.0.0.1:8766" ssh-ed25519 ...
    （這把金鑰只能轉送 127.0.0.1:8766，不能登入 shell、不能執行指令）
  - 停掉手動啟動的舊服務，安裝 systemd 使用者服務 chandra-ocr（--lazy：開機不占 GPU，第一次請求才載入模型；閒置 10 分鐘自動釋放 GPU）

【限制】
- systemd「使用者服務」只在該帳號有登入的工作階段時存在（桌面登入或 SSH 連線）。主機若重開機後沒人登入，服務不會自動起來。
  要讓它在沒人登入時也常駐，需管理者執行（選用）：sudo loginctl enable-linger h1201
  沒有登入工作階段時，setup 會停在「找不到 /run/user/…」並提示這一行。
- 服務只聽主機的 127.0.0.1:8766；主機上其他帳號仍可連到這個本機埠。
- 載入後約占 12GB 顯示記憶體（RTX 5090 共 32GB），辨識時 GPU 滿載；整頁約 30 秒起，字多的頁更久。

【之後的維護】
- 看服務狀態（在主機上）：systemctl --user status chandra-ocr
- 看紀錄：journalctl --user -u chandra-ocr -n 50
- 重新啟動：systemctl --user restart chandra-ocr
- 更新服務程式：重跑 setup-chandra-auto.bat（金鑰已存在不會重複加入）
- 移除服務（在主機上）：bash ~/python_work/journal_test/install-chandra-service.sh remove
- 移除金鑰：刪除 %USERPROFILE%\.ssh\id_ed25519_chandra*，並請主機擁有者從 ~/.ssh/authorized_keys 刪掉 journal-tunnel 那一行
- 不想自動開隧道：刪除或改名 %USERPROFILE%\.ssh\id_ed25519_chandra，start.bat 就會略過

【手動做法（不建議）】
一律先用 setup-chandra-auto.bat。若要手動上傳檔案，請注意 Windows 的換行（CRLF）會讓主機的 .sh 無法執行，
該腳本上傳前已轉成 LF；手動 scp 原檔會出錯。
