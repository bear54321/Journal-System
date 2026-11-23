#!/usr/bin/env bash
# 在 GPU 主機上執行（由 Windows 端的 setup-chandra-auto 呼叫，也可手動執行）：
#   1. 把服務檔放到 ~/python_work/journal_test
#   2. 把隧道金鑰（只能轉送 127.0.0.1:8766，不能開 shell）加進 ~/.ssh/authorized_keys
#   3. 停掉手動啟動的舊服務，裝成 systemd 使用者服務（開機自動啟動、當掉自動重啟；--lazy：用到才載入模型）
# 不需要 sudo。重複執行是安全的（金鑰已存在不會重複加入）。
set -euo pipefail
SRC="$(cd "$(dirname "$0")" && pwd)"
DEST="$HOME/python_work/journal_test"

mkdir -p "$DEST" "$HOME/.ssh"
chmod 700 "$HOME/.ssh"
for f in chandra_server.py analyze_local.py chandra-ocr.service install-chandra-service.sh; do
  [ -f "$SRC/$f" ] || { echo "缺少 $SRC/$f"; exit 1; }
  cp -f "$SRC/$f" "$DEST/$f"
done
echo "[1/3] 服務檔已放到 $DEST"

LINE="$SRC/authorized_line.txt"
if [ -s "$LINE" ]; then
  AK="$HOME/.ssh/authorized_keys"
  touch "$AK"; chmod 600 "$AK"
  BLOB="$(awk '{print $(NF-1)}' "$LINE")"
  if grep -qF "$BLOB" "$AK"; then
    echo "[2/3] 金鑰已經在 authorized_keys，不重複加入"
  else
    [ -s "$AK" ] && [ "$(tail -c1 "$AK" | wc -l)" -eq 0 ] && echo >> "$AK"
    cat "$LINE" >> "$AK"
    echo "[2/3] 已加入隧道金鑰（限制：只能轉送 127.0.0.1:8766）"
  fi
else
  echo "[2/3] 沒有金鑰檔，略過"
fi

# 手動啟動的服務（同一個埠）先停掉，避免和 systemd 服務搶埠
pkill -u "$(id -u)" -f "chandra_server.py --port 8766" 2>/dev/null || true
sleep 1

export XDG_RUNTIME_DIR="${XDG_RUNTIME_DIR:-/run/user/$(id -u)}"
if [ ! -d "$XDG_RUNTIME_DIR" ]; then
  echo "找不到 $XDG_RUNTIME_DIR：這個帳號目前沒有登入的工作階段，無法安裝 systemd 使用者服務。"
  echo "請管理者執行：sudo loginctl enable-linger $USER   然後重新執行本腳本。"
  exit 2
fi
echo "[3/3] 安裝 systemd 服務…"
bash "$DEST/install-chandra-service.sh"
