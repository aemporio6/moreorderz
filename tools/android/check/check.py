"""The phone agent on an emulator: quiet (no bar), the sign on the logo, the paper list, no internet -> goes by itself, one reminder a day.
Everything is made up; the 'tool' is the small server below. Run by .github/workflows/agent.yml."""
import http.server, json, os, re, subprocess, sys, threading, time
P = 'com.moreorderz.capture'; PICS = '/tmp/pics'; os.makedirs(PICS, exist_ok=True); GOT = []; SRV = [None]; bad = []

class H(http.server.BaseHTTPRequestHandler):
    def _a(self, o): b = json.dumps(o).encode(); self.send_response(200); self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(b))); self.end_headers(); self.wfile.write(b)
    def do_GET(self): self._a({'every': 20, 'items': [], 'code': 1, 'name': '0'})
    def do_POST(self):
        b = self.rfile.read(int(self.headers.get('Content-Length', 0)))
        if self.path == '/api/device/capture': GOT.append(re.findall(rb'filename="([^"]*)"', b)[0].decode())
        self._a({'items': []})
    def log_message(self, *a): pass
def server(on):
    if on and not SRV[0]:
        http.server.ThreadingHTTPServer.allow_reuse_address = True; SRV[0] = http.server.ThreadingHTTPServer(('0.0.0.0', 8099), H); threading.Thread(target=SRV[0].serve_forever, daemon=True).start()
    if not on and SRV[0]: SRV[0].shutdown(); SRV[0].server_close(); SRV[0] = None

def adb(*a): return subprocess.run(['adb', *a], capture_output=True, text=True, errors='replace').stdout
def sh(c): return adb('shell', c)
def pic(n): open(f'{PICS}/{n}.png', 'wb').write(subprocess.run(['adb', 'exec-out', 'screencap', '-p'], capture_output=True).stdout)
def ok(name, yes, more=''): print(('OK   ' if yes else 'FAIL ') + name, more, flush=True); (None if yes else bad.append(name))
def log(): return adb('logcat', '-d', '-s', 'MOAgent:I')
def clear(): adb('logcat', '-c')
def ui(): sh('uiautomator dump /sdcard/u.xml'); return sh('cat /sdcard/u.xml')
def at(x, text):
    m = re.search(r'<node [^>]*text="[^"]*' + text + r'[^"]*"[^>]*bounds="\[(\d+),(\d+)\]\[(\d+),(\d+)\]"', x); return ((int(m[1]) + int(m[3])) // 2, (int(m[2]) + int(m[4])) // 2) if m else None
def tap(x, text):
    p = at(x, text)
    if p: sh(f'input tap {p[0]} {p[1]}')
    return bool(p)
def wait(f, s=40):
    for _ in range(s):
        if f(): return True
        time.sleep(1)
    return False
def windows(): return sh('dumpsys window windows | grep -c "Window{.*' + P + '"').strip()

adb('root'); time.sleep(4); adb('wait-for-device'); print(adb('install', '-r', '-g', sys.argv[1]), adb('install', '-r', sys.argv[2]))
for c in ('SYSTEM_ALERT_WINDOW', 'MANAGE_EXTERNAL_STORAGE'): sh(f'appops set {P} {c} allow')
sh(f'pm grant {P} android.permission.POST_NOTIFICATIONS'); server(True)
W = '/sdcard/Android/media/com.whatsapp.w4b/WhatsApp Business/Media/WhatsApp Business Documents'
sh(f'mkdir -p "{W}"'); sh(f'echo invoice > "{W}/Made up invoice 1.pdf"'); sh(f'echo list > "{W}/Packing list \\\'A\\\' = 2.xlsx"')
sh("date"); hour = int(sh('date +%H').strip() or 0)
sh(f'mkdir -p /data/data/{P}/shared_prefs'); xml = f'<map><boolean name="on" value="true" /><string name="door">mod_{"a" * 64}</string><int name="rem_hour" value="{hour}" /></map>'
sh(f"echo '{xml}' > /data/data/{P}/shared_prefs/mo.xml"); own = sh(f'stat -c %u /data/data/{P}').strip(); sh(f'chown -R {own}:{own} /data/data/{P}/shared_prefs; restorecon -R /data/data/{P}')
time.sleep(9); clear(); sh(f'am start -n {P}/.Start'); time.sleep(6); pic('1_app')
ok('agent runs and the logo is on the screen', 'bubble true' in log(), log()[-200:])
ok('two papers found', wait(lambda: log().count('paper_new true') >= 2)); ok('one reminder of the day', wait(lambda: 'remind true' in log()))
n = sh('dumpsys notification --noredact'); ok('the reminder says how many', '2 papers wait' in n); ok('it makes no sound (low)', 'mo_day' in n)

# quiet: a screenshot lights the sign, no bar
sh('settings put secure enabled_accessibility_services ' + P + '/' + P + '.Seen'); sh('settings put secure accessibility_enabled 1'); sh('input keyevent HOME'); time.sleep(3); clear()
sh('input keyevent 120'); ok('a screenshot lights the sign', wait(lambda: 'hint' in log(), 15), log()[-200:]); time.sleep(4); pic('2_sign_after_screenshot')

# quiet: a chat with a file on the screen, nothing held down -> no sign at all; held down -> sign with its name; words -> sign
def logo():
    f = [tuple(map(int, m)) for m in re.findall(r'frame=\[(\d+),(\d+)\]\[(\d+),(\d+)\]', '\n'.join(b for b in re.split(r'\n(?=  Window #)', sh('dumpsys window windows')) if P in b.split('\n')[0]))]
    f = [r for r in f if 0 < r[2] - r[0] < 300] or [(0, 0, 0, 0)]; print('logo', f); sh(f'input tap {(f[0][0] + f[0][2]) // 2} {(f[0][1] + f[0][3]) // 2}'); time.sleep(2)
time.sleep(20); sh('am start -n com.moreorderz.fakechat/.Chat'); time.sleep(5); x = ui(); fp, tp = at(x, 'invoice 1.pdf'), at(x, 'OrderNumber77'); print(fp, tp); time.sleep(6); sh('am force-stop com.moreorderz.fakechat'); time.sleep(3); clear()
sh('am start -n com.moreorderz.fakechat/.Chat'); time.sleep(6); ok('a chat with a file, nothing held down: no sign', 'hint' not in log(), log()[-200:]); clear()
hold = lambda p: sh(f'input swipe {p[0]} {p[1]} {p[0]} {p[1]} 1100')
hold(fp); ok('a file held down lights the sign', wait(lambda: 'hint 📄' in log(), 12), log()[-200:]); time.sleep(1); pic('3_file'); logo(); pic('4_menu_file'); ok('the logo opens the menu', 'menu_open true' in log())
sh('am force-stop com.moreorderz.fakechat'); time.sleep(17); sh('am start -n com.moreorderz.fakechat/.Chat'); time.sleep(4); clear()
hold(tp); ok('selected words light the sign', wait(lambda: 'hint 📝' in log(), 12), log()[-200:]); time.sleep(1); logo(); pic('4_menu_words'); ok('no bar was shown', 'strip' not in log())
sh('am force-stop com.moreorderz.fakechat'); sh('input keyevent HOME'); time.sleep(16)

# no internet: Send once -> kept -> goes by itself
server(False); clear(); sh(f'am start -n {P}/.PaperList'); time.sleep(4); pic('5_list'); x = ui(); ok('Send is offered', tap(x, 'Send 2'))
ok('no internet: kept', wait(lambda: 'paper_send false' in log(), 40)); time.sleep(3); pic('6_kept'); ok('said in plain words', 'by itself' in ui()); ok('nothing arrived yet', not GOT)
sh(f'rm "{W}/Made up invoice 1.pdf"'); sh('input keyevent HOME'); server(True)
ok('internet back: both went by themselves', wait(lambda: len(GOT) >= 2, 120), str(GOT)); time.sleep(50); ok('each only once', len(GOT) == 2, str(GOT))
ok('the name is safe for the host', all(not re.search("[';=\"]", g) for g in GOT))
ok('never a crash', P not in sh('logcat -d -b crash')); print(sh('logcat -d -b crash')[-1500:]); pic('7_end'); print(log()[-3000:])
for f in sorted(os.listdir(PICS)):      # small copies in the log, all of it made up
    try:
        import base64, io; from PIL import Image; o = io.BytesIO(); Image.open(f'{PICS}/{f}').convert('RGB').resize((432, 960)).save(o, 'JPEG', quality=55); print('PIC ' + f + ' ' + base64.b64encode(o.getvalue()).decode())
    except Exception as e: print('no copy', f, e)
print('FAILED: ' + ', '.join(bad) if bad else 'ALL OK'); sys.exit(1 if bad else 0)
