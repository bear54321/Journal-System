#!/usr/bin/env bash
# 在 GPU 主機上，用「要執行服務的那個帳號」執行（不需要 sudo，除了最後選用的一步）。
# 作用：把 Chandra OCR 服務安裝成使用者層級的 systemd 服務——當掉自動重啟，不用每次手動啟動。
# --lazy：開機時不載入模型、不占 GPU；第一次收到請求才載入，閒置 10 分鐘自動釋放。
# 解除安裝：bash install-chandra-service.sh remove
set -euo pipefail
cd "$(dirname "$0")"
UNIT=chandra-ocr.service

if [ "${1:-}" = "remove" ]; then
  systemctl --user disable --now "$UNIT" || true
  rm -f "$HOME/.config/systemd/user/$UNIT"
  systemctl --user daemon-reload
  echo "已移除 $UNIT"
  exit 0
fi

export XDG_RUNTIME_DIR="${XDG_RUNTIME_DIR:-/run/user/$(id -u)}" # 非互動的 ssh 工作階段沒有設，systemctl --user 會連不上
WORKDIR="$HOME/python_work/journal_test"
PY="$HOME/python_work/chandra-env/bin/python"
[ -f "$WORKDIR/chandra_server.py" ] || { echo "找不到 $WORKDIR/chandra_server.py，請先上傳"; exit 1; }
[ -f "$WORKDIR/analyze_local.py" ]  || { echo "找不到 $WORKDIR/analyze_local.py，請先上傳"; exit 1; }
[ -x "$PY" ] || { echo "找不到 Python 環境 $PY"; exit 1; }

mkdir -p "$HOME/.config/systemd/user"
cp "$UNIT" "$HOME/.config/systemd/user/$UNIT"
systemctl --user daemon-reload
systemctl --user enable --now "$UNIT"
sleep 2
systemctl --user --no-pager status "$UNIT" | head -12
echo
echo "測試：curl -s http://127.0.0.1:8766/ping   （應回 ok）"
echo "看紀錄：journalctl --user -u $UNIT -f"
echo
echo "【選用】要讓服務在開機後、沒有人登入桌面時也會跑，需要管理者執行："
echo "  sudo loginctl enable-linger $USER"
echo "沒做這一步時，只有這個帳號登入中（例如桌面或 SSH 連線）服務才會在。"
