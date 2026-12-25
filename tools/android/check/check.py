"""The phone agent on an emulator: quiet (no bar), the sign on the logo, the paper list, no internet -> goes by itself, one reminder a day.
Everything is made up; the 'tool' is the small server below. Run by .github/workflows/agent.yml."""
import base64, hashlib, http.server, json, os, re, subprocess, sys, threading, time
P = 'com.moreorderz.capture'; TOK = 'made_up_link_' + 'b' * 24; PARTS = {}; PICS = '/tmp/pics'; os.makedirs(PICS, exist_ok=True); GOT = []; MT = []; BACK = []; TXT = []; SAY = {'mt': True, 'mo': ''}; IDS = {}; SRV = [None]; bad = []

class H(http.server.BaseHTTPRequestHandler):
    def _a(self, o): b = json.dumps(o).encode(); self.send_response(200); self.send_header('Content-Type', 'application/json'); self.send_header('Content-Length', str(len(b))); self.end_headers(); self.wfile.write(b)
    def do_GET(self): self._a({'every': 20, 'items': [], 'code': 1, 'name': '0'})
    def do_POST(self):
        b = self.rfile.read(int(self.headers.get('Content-Length', 0)))
        if self.path == '/api/device/capture':
            if SAY['mo'] == 'busy': SAY['mo'] = ''; self.send_response(503); self.send_header('Content-Length', '0'); self.end_headers(); BACK.append(('503', 0)); return
            if b'filename="' in b:
                n = re.findall(rb'filename="([^"]*)"', b)[0].decode()
                if n in IDS: print('MO again', n, flush=True); return self._a({'items': [{'id': IDS[n], 'was': 'NEW', 'again': 'Already here'}]})
                GOT.append(n)
                if SAY['mo'] == 'cut': SAY['mo'] = ''; IDS[n] = 777; BACK.append(('cut', 0)); self.connection.shutdown(2); self.close_connection = True; return      # it arrived, the answer never came
            else: TXT.append(json.loads(b)['text'])
            return self._a({'items': [{'id': 100 + len(GOT) + len(TXT)}]})
        m = re.match(r'/api/device/capture/(\d+)/back', self.path)
        if m: BACK.append(('MO', int(m[1]))); return self._a({'message': 'Set aside.'})
        if self.path == '/gw': return self._a(self.mytool(json.loads(b)))      # the same words MY TOOL's own server uses
        self._a({'items': []})
    def mytool(self, j):
        print('GW ' + json.dumps({k: (v if k != 'b64' else len(v)) for k, v in j.items()}, ensure_ascii=False), flush=True)
        if j.get('tok') != TOK: return {'ok': False, 'error': 'This upload link is not active. Please ask for a new one.'}
        if j['op'] == 'supplierInfo': return {'ok': True, 'name': 'My phone', 'orders': [], 'brief': {'orders': [{'t': '953 · made up brush'}, {'t': '954 · made up bowl'}]}}
        if not SAY['mt']: return {'ok': False, 'error': 'made-up refusal'}
        if j['op'] == 'supplierUpload':
            d = base64.b64decode(j['b64']); assert hashlib.sha256(d).hexdigest() == j['sha']; MT.append(j); return {'ok': True, 'sha': j['sha'], 'name': j['name'], 'placed': 'purchases:PO-26-0953' if j['note'].startswith('For 953') else ''}
        if j['op'] == 'supplierPart':
            if j.get('ask'): return {'ok': True, 'have': sorted(PARTS)}
            if j.get('end'):
                d = b''.join(PARTS[i] for i in range(j['n'])); PARTS.clear(); good = len(d) == j['size'] and hashlib.sha256(d).hexdigest() == j['sha']; MT.append(j) if good else None; return {'ok': good, 'sha': j['sha'], 'placed': ''}
            d = base64.b64decode(j['b64']); assert hashlib.sha256(d).hexdigest() == j['ph']; PARTS[j['i']] = d; return {'ok': True, 'have': sorted(PARTS)}
        if j['op'] == 'supplierBack':
            hit = [x for x in MT if x['once'] == j['once'] and x['sha'] == j['sha'] and x['note'] == j['note'] and x['kind'] == j['kind']]; BACK.append(('MT', len(hit))); return {'ok': bool(hit)} if hit else {'ok': False, 'error': 'MY TOOL does not know this sending'}
        return {'ok': False, 'error': '?'}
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
def exact(x, t):
    m = re.search(r'<node [^>]*text="' + re.escape(t) + r'"[^>]*bounds="\[(\d+),(\d+)\]\[(\d+),(\d+)\]"', x); return ((int(m[1]) + int(m[3])) // 2, (int(m[2]) + int(m[4])) // 2) if m else None
def only(t):
    p = exact(ui(), t)
    if p: sh(f'input tap {p[0]} {p[1]}'); time.sleep(1.5)
    return bool(p)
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

adb('root'); time.sleep(4); adb('wait-for-device'); print(adb('install', '-r', '-g', sys.argv[3]), adb('install', '-r', sys.argv[2]))      # first the OLD agent, as on his phone
for c in ('SYSTEM_ALERT_WINDOW', 'MANAGE_EXTERNAL_STORAGE'): sh(f'appops set {P} {c} allow')
sh(f'pm grant {P} android.permission.POST_NOTIFICATIONS'); server(True)
W = '/sdcard/Android/media/com.whatsapp.w4b/WhatsApp Business/Media/WhatsApp Business Documents'
sh(f'mkdir -p "{W}"'); sh(f'echo invoice > "{W}/Made up invoice 1.pdf"'); sh(f'echo list > "{W}/Packing list \\\'A\\\' = 2.xlsx"')
sh("date"); hour = int(sh('date +%H').strip() or 0)
sh(f'mkdir -p /data/data/{P}/shared_prefs'); xml = f'<map><boolean name="on" value="true" /><boolean name="guide" value="true" /><string name="door">mod_{"a" * 64}</string><int name="rem_hour" value="{hour}" /></map>'
sh(f"echo '{xml}' > /data/data/{P}/shared_prefs/mo.xml"); own = sh(f'stat -c %u /data/data/{P}').strip(); sh(f'chown -R {own}:{own} /data/data/{P}/shared_prefs; restorecon -R /data/data/{P}')
sh(f'am start -n {P}/.Start'); time.sleep(6); print('old version', sh(f'dumpsys package {P} | grep versionName')); print(adb('install', '-r', sys.argv[1])); x = sh(f'cat /data/data/{P}/shared_prefs/mo.xml'); ok('installed over the old one, his connection is kept', 'mod_' in x and 'versionName=14' in sh(f'dumpsys package {P} | grep versionName'), sh(f'dumpsys package {P} | grep versionName').strip())
sh(f"sed -i '/rem_day/d' /data/data/{P}/shared_prefs/mo.xml")      # the old agent has reminded today already – once a day is right; here a new day begins
time.sleep(3); clear(); sh(f'am start -n {P}/.Start'); time.sleep(6); pic('1_app')
ok('agent runs and the logo is on the screen', 'bubble true' in log(), log()[-200:])
ok('two papers found', wait(lambda: log().count('paper_new true') >= 2)); ok('one reminder of the day', wait(lambda: 'remind true' in log()))
n = sh('dumpsys notification --noredact'); ok('the reminder says how many', '2 new files on this phone' in n); ok('it makes no sound (low)', 'mo_day' in n)

# quiet: a screenshot lights the sign, no bar
sh('settings put secure enabled_accessibility_services ' + P + '/' + P + '.Seen'); sh('settings put secure accessibility_enabled 1'); sh('input keyevent HOME'); time.sleep(3); clear()
sh('input keyevent 120'); ok('a screenshot lights the sign', wait(lambda: 'hint' in log(), 15), log()[-200:]); time.sleep(4); pic('2_sign_after_screenshot')

# quiet: a chat with a file on the screen, nothing held down -> no sign at all; held down -> sign with its name; words -> sign
def logo(menu=False):
    f = [tuple(map(int, m)) for m in re.findall(r'frame=\[(\d+),(\d+)\]\[(\d+),(\d+)\]', '\n'.join(b for b in re.split(r'\n(?=  Window #)', sh('dumpsys window windows')) if P in b.split('\n')[0]))]
    f = [r for r in f if 0 < r[2] - r[0] < 300] or [(0, 0, 0, 0)]; print('logo', f); x, y = (f[0][0] + f[0][2]) // 2, (f[0][1] + f[0][3]) // 2; sh(f'input swipe {x} {y} {x} {y} 1000' if menu else f'input tap {x} {y}'); time.sleep(2)
time.sleep(20); sh('am start -n com.moreorderz.fakechat/.Chat'); time.sleep(5); x = ui(); fp, tp = at(x, 'invoice 1.pdf'), at(x, 'OrderNumber77'); print(fp, tp); time.sleep(6); sh('am force-stop com.moreorderz.fakechat'); time.sleep(3); clear()
sh('am start -n com.moreorderz.fakechat/.Chat'); time.sleep(6); ok('a chat with a file, nothing held down: no sign', 'hint' not in log(), log()[-200:]); clear()
hold = lambda p: sh(f'input swipe {p[0]} {p[1]} {p[0]} {p[1]} 1100')
hold(fp); ok('a file held down lights the sign', wait(lambda: 'hint 📄' in log(), 12), log()[-200:]); time.sleep(1); pic('3_file'); clear(); logo(); pic('4_one_tap'); ok('one tap: the file lies in the basket, nothing opened', wait(lambda: 'take true' in log(), 10) and 'fakechat' in sh('dumpsys activity activities | grep -i resumed'), log()[-200:])
sh('am force-stop com.moreorderz.fakechat'); time.sleep(17); sh('am start -n com.moreorderz.fakechat/.Chat'); time.sleep(4); clear()
hold(tp); ok('selected words light the sign', wait(lambda: 'hint 📝' in log(), 12), log()[-200:]); time.sleep(1); clear(); logo(); ok('one tap: the words lie in the basket', wait(lambda: 'take true' in log(), 10), log()[-200:]); clear(); sh('input keyevent 120'); wait(lambda: 'hint 🖼' in log(), 15); time.sleep(1); clear(); logo(); ok('one tap: the screenshot too', wait(lambda: 'take true' in log(), 10), log()[-200:]); time.sleep(9); clear(); logo(True); pic('4_menu'); ok('holding the logo: the old menu', 'menu_open true' in log()); ok('no bar was shown', 'strip' not in log())
sh('am force-stop com.moreorderz.fakechat'); sh('input keyevent HOME'); time.sleep(16)

# no internet: Send once -> kept -> goes by itself (not joined to MY TOOL yet)
def scr(t, up=1):
    x = ui()
    for _ in range(5):
        if at(x, t): return x
        sh('input swipe 540 1700 540 900 300' if up else 'input swipe 540 900 540 1700 300'); time.sleep(1); x = ui()
    return x
def press(t, up=1): r = tap(scr(t, up), t); time.sleep(1.5); return r
def lst(): sh(f'am force-stop com.moreorderz.fakechat; am start -n {P}/.Basket'); time.sleep(4)
sh(f'kill -9 $(pidof {P})'); time.sleep(3); sh(f'am start -n {P}/.Start'); time.sleep(4); lst(); pic('5_basket'); x = ui(); ok('after a crash all three are still in the basket', 'Basket · 3 things' in x, re.findall('Basket[^"]*', x)[:1]); ok('it says what they are', 'Screenshot' in x and 'OrderNumber77' in x)
ok('taken already: not a second time under New', 'New on this phone · 1' in x)
for _ in range(3): only('✕'); only('Take it out')
lst(); ok('taken out: the basket is empty', 'Basket is empty' in ui()); server(False); clear(); ok('+ Take', press(r'\+ Take')); time.sleep(3); ok('+ Take the second', press(r'\+ Take')); time.sleep(3); lst(); ok('Send is offered', only('MoreOrderz')); ok('it asks once more', press('Yes, send')); time.sleep(1); pic('6_ten_seconds'); ok('10 seconds: Undo is there', at(ui(), 'Undo') is not None); press('Undo'); time.sleep(1); ok('Undo: both lie in the basket again', 'Basket · 2 things' in ui()); only('MoreOrderz'); press('Yes, send')
time.sleep(14); x = ui(); pic('7_kept'); ok('no internet: kept, in plain words', 'it goes by itself' in x); ok('nothing arrived yet', not GOT)
sh(f'rm "{W}/Made up invoice 1.pdf"'); sh('input keyevent HOME'); server(True)
ok('internet back: both went by themselves', wait(lambda: len(GOT) >= 2, 150), str(GOT)); time.sleep(50); ok('each only once', len(GOT) == 2, str(GOT))
ok('the name is safe for the host', all(not re.search("[';=\"]", g) for g in GOT)); ok('MY TOOL got nothing (not joined)', not MT)

# several files at once, without MY TOOL; the inner window for marking opens
def two(a, b): sh('am force-stop com.moreorderz.fakechat'); sh(f"am start -n com.moreorderz.fakechat/.Chat -e two '{a}|{b}'"); time.sleep(5)
sh('mkdir -p /sdcard/Download; echo q1 > /sdcard/Download/Alpha_quote.pdf; echo q2 > /sdcard/Download/Beta_packing.pdf; echo q3 > /sdcard/Download/Gamma_invoice.pdf; echo q4 > /sdcard/Download/Delta_packing.pdf')
n = len(GOT); two('/sdcard/Download/Alpha_quote.pdf', '/sdcard/Download/Beta_packing.pdf'); x = ui(); pic('7b_two_files'); ok('two files at once, only MoreOrderz offered', '2 files' in x and 'Send to MoreOrderz' in x and 'MY TOOL' not in x); press('Send to MoreOrderz'); press('Yes, send'); press('Send now'); ok('both files went', wait(lambda: len(GOT) == n + 2, 30), str(GOT[n:])); press('Close'); sh('input keyevent HOME')

# joined to MY TOOL: both, undo, take back, one tool down
def share(p, mt='application/pdf'): sh(f'am start -W -n {P}/.SendTo -a android.intent.action.SEND -t {mt} --eu android.intent.extra.STREAM "file://{p}"'); time.sleep(4)
sh(f'am force-stop {P}'); time.sleep(2); x = sh(f'cat /data/data/{P}/shared_prefs/mo.xml'); x = x.replace('</map>', f'<string name="mt_tok">{TOK}</string></map>'); open('/tmp/mo.xml', 'w').write(x); adb('push', '/tmp/mo.xml', f'/data/data/{P}/shared_prefs/mo.xml'); sh(f'chown {own}:{own} /data/data/{P}/shared_prefs/mo.xml; restorecon -R /data/data/{P}')
sh('settings put secure enabled_accessibility_services ' + P + '/' + P + '.Seen'); sh(f'am start -n {P}/.Start'); time.sleep(6); sh('mkdir -p /sdcard/Download'); sh('echo one > "/sdcard/Download/Invoice_953.pdf"'); sh('echo two > "/sdcard/Download/cat_story.pdf"'); sh('dd if=/dev/urandom of=/sdcard/Download/Packing_big.pdf bs=1024 count=1500'); g0 = len(GOT)
share('/sdcard/Download/Invoice_953.pdf'); pic('8_where'); x = ui(); ok('three choices', all(at(x, t) for t in ('MoreOrderz', 'MY TOOL', 'Both'))); ok('an invoice: both is suggested', 'Both, suggested' in x)
ok('Both pressed', press('Both')); ok('the order list of MY TOOL', press('Order: none')); pic('9_orders'); ok('order chosen', press('953 · made')); pic('10_sure'); ok('sure', press('Yes, send')); time.sleep(1); ok('Undo pressed', press('Undo')); time.sleep(14); ok('undone: nobody got it', len(GOT) == g0 and not MT, str(MT)); lst(); ok('undone: it lies in the basket', 'Invoice_953.pdf' in ui()); sh('input keyevent HOME')
share('/sdcard/Download/Invoice_953.pdf'); press('Both'); press('Order: none'); press('953 · made'); press('Yes, send'); pic('11_goes_in'); ok('both arrived', wait(lambda: len(GOT) == g0 + 1 and len(MT) == 1, 40), f'{len(GOT) - g0} {len(MT)}'); time.sleep(3); pic('12_done')
ok('MY TOOL knows the order and the kind', bool(MT) and MT[0]['note'].startswith('For 953 · Invoice / PI') and MT[0]['kind'] == 'Invoice / PI', str(MT and MT[0]['note'])); x = ui(); ok('says where it is in each tool', 'on PO-26-0953' in x and 'To place' in x)
ok('Take it back', press('Take it back')); time.sleep(1); ok('asks first', press('Yes, take it back')); ok('taken back from both', wait(lambda: ('MT', 1) in BACK and any(b[0] == 'MO' for b in BACK), 20), str(BACK)); time.sleep(2); pic('13_taken_back'); press('OK'); sh('input keyevent BACK')
SAY['mt'] = False; n = len(GOT); share('/sdcard/Download/Packing_big.pdf'); press('Both'); press('Yes, send'); press('Send now'); ok('one tool says no: the other has it', wait(lambda: len(GOT) == n + 1, 40)); time.sleep(4); pic('14_one_says_no'); ok('the reason is shown', 'made-up refusal' in ui()); sh('input keyevent BACK'); SAY['mt'] = True
lst(); ok('Try again', press('Try again')); ok('only the missing one goes, in pieces, whole', wait(lambda: len(MT) == 2 and len(GOT) == n + 1, 60), f'{len(MT)} {len(GOT) - n}')
share('/sdcard/Download/cat_story.pdf'); x = ui(); press('MY TOOL'); press('Yes, send'); press('Send now'); ok('only MY TOOL', wait(lambda: len(MT) == 3, 30) and len(GOT) == n + 1); sh('input keyevent BACK')
share('/sdcard/Download/cat_story.pdf'); ok('next time it knows his choice for such a name', 'MY TOOL, suggested' in ui()); sh('input keyevent BACK')
sh(f"am start -W -n {P}/.SendTo -a android.intent.action.SEND -t text/plain --es android.intent.extra.TEXT 'Order-number-77'"); time.sleep(3); press('MoreOrderz'); press('Yes, send'); press('Send now'); ok('words go too', wait(lambda: TXT[-1:] == ['Order-number-77'], 30), str(TXT)); sh('input keyevent BACK')
# found on the second look (25-12 night): the tool is busy, the line breaks after it arrived, our own settings are nobody's paper
SAY['mo'] = 'busy'; n = len(GOT); sh('echo busy > /sdcard/Download/busy_day.pdf'); share('/sdcard/Download/busy_day.pdf'); press('MoreOrderz'); press('Yes, send'); press('Send now'); ok('busy tool: tried again by itself', wait(lambda: ('503', 0) in BACK and len(GOT) == n + 1, 150), str(BACK[-2:])); sh('input keyevent BACK')
SAY['mo'] = 'cut'; n = len(GOT); sh('echo cut > /sdcard/Download/cut_line.pdf'); share('/sdcard/Download/cut_line.pdf'); press('MoreOrderz'); press('Yes, send'); press('Send now')
ok('line broke after it arrived: no second copy, and it is known', wait(lambda: 'waits in' in ui(), 60), str(GOT[n:])); ok('and it can still be taken back', press('Take it back') and press('Yes, take it back') and wait(lambda: ('MO', 777) in BACK, 20), str(BACK[-2:])); press('OK'); sh('input keyevent BACK')
share(f'/data/data/{P}/shared_prefs/mo.xml', 'text/xml'); ok('its own settings are never sent', 'cannot be sent' in ui()); sh('input keyevent BACK')
n = len(MT); two('/sdcard/Download/Gamma_invoice.pdf', '/sdcard/Download/Delta_packing.pdf'); press('Both'); press('Yes, send'); press('Send now'); ok('two files at once: each with its own kind', wait(lambda: len(MT) == n + 2, 40) and sorted(j['kind'] for j in MT[n:]) == ['Invoice / PI', 'Packing list'], str([j['kind'] for j in MT[n:]])); sh('input keyevent BACK')
# an Undo teaches nothing
sh('echo z > /sdcard/Download/zebra_talk.pdf'); share('/sdcard/Download/zebra_talk.pdf'); x = ui(); d0 = re.search('(MoreOrderz|MY TOOL|Both), suggested', x)[1]; other = 'MY TOOL' if d0 == 'MoreOrderz' else 'MoreOrderz'; press(other); press('Yes, send'); press('Undo'); time.sleep(1); share('/sdcard/Download/zebra_talk.pdf'); ok('an Undo is not learned as his choice', d0 + ', suggested' in ui(), d0); sh('input keyevent BACK')
# the phone kills the app inside the 10 seconds
n = len(GOT); share('/sdcard/Download/zebra_talk.pdf'); press('MoreOrderz'); press('Yes, send'); sh(f'kill -9 $(pidof {P})'); ok('app killed inside the 10 seconds: it still goes, once', wait(lambda: len(GOT) == n + 1, 150)); time.sleep(5); ok('really once', len(GOT) == n + 1)
# refused after the window was closed: he is told, quietly
SAY['mt'] = False; sh('echo y > /sdcard/Download/yak_talk.pdf'); share('/sdcard/Download/yak_talk.pdf'); press('MY TOOL'); press('Yes, send'); press('Close .it goes'); sh('input keyevent HOME'); ok('refused later: one quiet line says so', wait(lambda: 'did not arrive' in sh('dumpsys notification --noredact'), 40)); pic('17_refused_later'); SAY['mt'] = True; n = len(MT)
lst(); press('Try again'); ok('then it goes, and the line is gone', wait(lambda: len(MT) == n + 1, 40) and wait(lambda: '1 thing did not arrive' not in sh('dumpsys notification --noredact | grep -A60 NotificationRecord.*' + P), 20)); sh('input keyevent HOME')
# marking window
share('/sdcard/Download/zebra_talk.pdf'); clear(); press('Mark it'); time.sleep(4); ok('the marking window opens', P + '/.Go' in sh('dumpsys activity activities | grep -i resumed')); pic('18_mark'); sh('input keyevent HOME')
# what is in a paper is read on the phone and said in one line (all made up)
import papers; papers.make('/tmp/pp'); [adb('push', '/tmp/pp/' + f, W + '/' + f) for f in sorted(os.listdir('/tmp/pp'))]; sh(f'cp /sdcard/Download/cat_story.pdf "{W}/Packing list 9.pdf"'); time.sleep(14); clear(); lst(); time.sleep(12); pic('15_list_two_tools')
seen = ''
for _ in range(9): seen += ui(); sh('input swipe 540 1600 540 900 400'); time.sleep(1)
pic('16_list_down'); print('READ', [t for t in dict.fromkeys(re.findall(r'text="([^"]{12,220})"', seen)) if '·' in t], log()[-600:])
ok('an Excel invoice: goods, amount, cartons, pieces', 'Invoice · Enamel camping mug' in seen and 'CNY 1,560.00 · 3 cartons · 156 pcs' in seen); ok('an old Excel too', 'Packing list · Steel kettle' in seen and '5 cartons · 110 pcs' in seen); ok('a PDF bill with its amount', 'USD 300.00' in seen); ok('a Chinese PDF', 'CNY 640.00' in seen); ok('a broken PDF: its name, no crash', 'Packing list 9.pdf' in seen)
for _ in range(12): sh('input swipe 540 700 540 1700 200')
time.sleep(1); x = ui(); ok('Not business', press('Not business')); ok('and back again', press('Put it back')); [sh('input swipe 540 700 540 1700 200') for _ in range(12)]; ok('Look opens', press('Look')); time.sleep(3); pic('17_look'); sh('input keyevent BACK')
press('What I sent'); pic('16_what_I_sent'); sh('input keyevent HOME')
# the whole phone, every way in, one Send for all to both tools
sh(f'am force-stop {P}'); sh(f'rm -f /data/data/{P}/files/tray.json'); sh('settings put secure enabled_accessibility_services ' + P + '/' + P + '.Seen'); sh(f'am start -n {P}/.Start'); time.sleep(4); clear(); n, m, k = len(GOT), len(MT), len(TXT)
def clip(a): sh(f'am start -W -n {P}/.Clip ' + a); time.sleep(3)
sh('mkdir -p /sdcard/Download/WeiXin; echo a1 > /sdcard/Download/WeiXin/Moon_invoice.pdf; echo a2 > /sdcard/Download/Star_label.pdf; echo a3 > /sdcard/Download/Sun_photo.jpg')
clip('-a android.intent.action.SEND -t application/pdf --eu android.intent.extra.STREAM "file:///sdcard/Download/Star_label.pdf"'); clip('-a android.intent.action.SEND -t application/pdf --eu android.intent.extra.STREAM "file:///sdcard/Download/Star_label.pdf"'); clip('-a android.intent.action.SEND -t image/jpeg --eu android.intent.extra.STREAM "file:///sdcard/Download/Sun_photo.jpg"'); clip("-a android.intent.action.SEND -t text/plain --es android.intent.extra.TEXT 'Your-parcel RR473124829GB is-on-its-way'"); clip(f'-a android.intent.action.SEND -t text/xml --eu android.intent.extra.STREAM "file:///data/data/{P}/shared_prefs/mo.xml"')
lst(); pic('18_basket'); x = ui(); ok('from Share: two files and a message, the same one only once, never its own settings', 'Basket · 3 things' in x, re.findall('Basket[^"]*', x)[:1]); ok('a tracking number is called by its name', 'Tracking number · Royal Mail · RR473124829GB' in x)
sn = ''
for _ in range(8): sn += ui(); sh('input swipe 540 1500 540 700 400'); time.sleep(1)
ok('a file in Downloads › WeiXin stands under New on this phone', 'Moon_invoice.pdf' in sn and 'Downloads' in sn); [sh('input swipe 540 700 540 1700 200') for _ in range(12)]
p = re.search(r'content-desc="Goes: Sun_photo.jpg"[^>]*bounds="\[(\d+),(\d+)\]\[(\d+),(\d+)\]"', ui()); sh(f'input tap {(int(p[1]) + int(p[3])) // 2} {(int(p[2]) + int(p[4])) // 2}') if p else None; time.sleep(1.5); ok('one may stay', 'Send 2 things to' in ui()); ok('one Send for all', only('Both') and press('Yes, send')); pic('18_sending')
ok('all of them arrived in both tools', wait(lambda: len(GOT) == n + 1 and len(TXT) == k + 1 and len(MT) == m + 2, 60), f'{len(GOT) - n} {len(TXT) - k} {len(MT) - m}'); ok('MY TOOL is told it is a tracking number', any(j['kind'] == 'Freight / tracking number' for j in MT[m:]), str([j['kind'] for j in MT[m:]])); time.sleep(3); lst(); ok('what should stay is still there', 'Basket · 1 thing' in ui()); only('?'); pic('18_guide'); ok('the guide', '1. Take' in ui()); sh('input keyevent BACK')
# Choose a file: the phone's own list, then the same window
sh(f"am start -n {P}/.Go -a com.moreorderz.capture.PICK -t '*/*' --ez many true"); time.sleep(9); pic('19_choose'); x = ui(); fs = re.findall(r'text="(Screenshot_[^"]+png)"', x); print('picker', fs); tap(x, fs[0] if fs else 'zzz'); time.sleep(5); pic('20_chosen'); x = ui(); ok('a chosen file opens the window with the three buttons', bool(fs) and fs[0] in x and 'Both' in x); sh('input keyevent BACK'); sh('input keyevent HOME')
sh(f"am start -n {P}/.Go -a com.moreorderz.capture.PICK -t '*/*' --ez many true"); time.sleep(6); x = ui(); hold(at(x, fs[0]) or (540, 700)); time.sleep(2); tap(ui(), fs[1]); time.sleep(2); pic('21_two_chosen'); x = ui(); (tap(x, 'SELECT') or tap(x, 'Select') or tap(x, 'OPEN') or tap(x, 'Open')); time.sleep(5); pic('22_two_in'); ok('two files chosen at once', '2 files' in ui()); sh('input keyevent BACK'); lst(); ok('Files in the basket', press('Files')); time.sleep(5); x = ui(); g = re.findall(r'text="(Screenshot_[^"]+png)"', x); tap(x, g[0] if g else 'zzz'); time.sleep(5); pic('23_from_files'); ok('chosen: it lies in the basket', 'Basket · 2 things' in ui(), re.findall('Basket[^"]*', ui())[:1]); ok('Pictures', press('Pictures')); time.sleep(5); pic('24_pictures'); sh('input keyevent BACK'); sh('input keyevent HOME')
ok('never a crash', P not in sh('logcat -d -b crash')); print(sh('logcat -d -b crash')[-1500:]); pic('99_end'); print(log()[-3000:])
for f in sorted(os.listdir(PICS)):      # small copies in the log, all of it made up
    try:
        import base64, io; from PIL import Image; o = io.BytesIO(); Image.open(f'{PICS}/{f}').convert('RGB').resize((432, 960)).save(o, 'JPEG', quality=55); print('PIC ' + f + ' ' + base64.b64encode(o.getvalue()).decode())
    except Exception as e: print('no copy', f, e)
print('FAILED: ' + ', '.join(bad) if bad else 'ALL OK'); sys.exit(1 if bad else 0)
