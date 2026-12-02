@echo off
cd /d "%~dp0.."

echo Starting RobotSys YOLO26n inference server on http://127.0.0.1:8765 ...
start "RobotSys YOLO26n Server" cmd /k ".\storage\app\private\waste-training\yolo-windows-env\Scripts\python.exe resources\ml\trash_detection.py serve --weights storage\app\private\waste-training\yolo-esp32-finetune-20261130\run-esp32-v1\weights\best.pt --host 127.0.0.1 --port 8765 --imgsz 416"

echo.
echo Starting RobotSys Laravel server on http://0.0.0.0:8000 ...
echo   - Laptop browser: http://127.0.0.1:8000
powershell -NoProfile -Command "$ip = (Get-NetIPAddress -InterfaceAlias 'Wi-Fi' -AddressFamily IPv4 -ErrorAction SilentlyContinue | Select-Object -First 1 -ExpandProperty IPAddress); $m = (netsh wlan show interfaces | Select-String '^\s*SSID\s*:\s*(.+)$' | Select-Object -First 1); $ssid = if ($m) { $m.Matches[0].Groups[1].Value.Trim() } else { 'Disconnected' }; if ($ip) { Write-Host ('  - Current Wi-Fi: ' + $ssid + ' (Laptop IP: ' + $ip + ')'); Write-Host ('  - Phone URL (Dataset Capture): http://' + $ip + ':8000/dashboard/dataset-capture'); Write-Host ('  - Phone URL (Dashboard):       http://' + $ip + ':8000'); if ($ip -notlike '192.168.4.*') { Write-Host '  [!] Laptop is NOT on TrashCollector_CAM / TrashCollector_Robot yet. Connect first, then re-run or check ipconfig.' } } else { Write-Host '  [!] Wi-Fi is not connected. Connect to TrashCollector_CAM or TrashCollector_Robot first.' }"
echo   - Main ESP32: http://192.168.4.1
echo   - ESP32-CAM:  http://192.168.4.2
echo   - Tip: Turn OFF Mobile Data on your phone when using TrashCollector_CAM / TrashCollector_Robot.
echo.
php artisan serve --host=0.0.0.0 --port=8000
