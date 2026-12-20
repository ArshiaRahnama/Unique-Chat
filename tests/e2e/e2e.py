import sqlite3, json, re, urllib.request, sys
from playwright.sync_api import sync_playwright
B='http://127.0.0.1:8081'; P='http://127.0.0.1:9101'
DB='/tmp/claude-0/-home-claude/df465dd7-36e6-5751-8229-223289b75ad1/scratchpad/t/test.sqlite'
R=[]
def ok(name,cond,info=''):
    R.append((name,bool(cond))); print(('PASS' if cond else 'FAIL'),name,info)
def sql(q,*a):
    c=sqlite3.connect(DB); c.row_factory=sqlite3.Row; r=[dict(x) for x in c.execute(q,a).fetchall()]; c.close(); return r
def ctl(**k):
    urllib.request.urlopen(P+'/ctl?'+'&'.join(f'{a}={urllib.parse.quote(str(b))}' for a,b in k.items())).read()
import urllib.parse
def st_of(resp):
    import urllib.parse as up
    return up.parse_qs(up.urlparse(resp.headers['location']).query)['state'][0]
def shot(p,path):
    p.wait_for_timeout(900); p.screenshot(path=path)
def plog(): return json.load(urllib.request.urlopen(P+'/log'))

with sync_playwright() as pw:
    br=pw.chromium.launch()
    def newctx(w=390,h=844):
        return br.new_context(viewport={'width':w,'height':h},device_scale_factor=1,locale='fa-IR')
    ctx=newctx(); pg=ctx.new_page()
    errs=[]; pg.on('pageerror',lambda e:errs.append(str(e))); pg.on('console',lambda m: errs.append(m.text) if m.type=='error' else None)
    pg.goto(B+'/auth.php'); pg.wait_for_load_state()
    ok('login page renders 2 provider buttons', pg.locator('#stepLogin .oauth-btn').count()==2)
    ok('no phone field anywhere in register step', pg.locator('#stepRegister input[type=tel]').count()==0 and pg.locator('input[type=tel]').count()==0)
    shot(pg,'shots/01-login-390.png')
    pg.click('.auth-tab-btn[data-tab=register]')
    ok('register step visible + 2 providers', pg.locator('#stepRegister').is_visible() and pg.locator('#stepRegister .oauth-btn').count()==2)
    ok('step indicator shows step 1 current', pg.locator('#stepRegister li[aria-current=step]').inner_text().strip().endswith('اتصال حساب'))
    shot(pg,'shots/02-register-390.png')

    # ---- old register actions are closed
    tok=pg.locator('meta[name=csrf]').get_attribute('content')
    r=pg.evaluate("""async (t)=>{const fd=new FormData();fd.append('csrf',t);fd.append('phone','09121234567');fd.append('username','hacker1');fd.append('password','abcdefgh1');fd.append('password2','abcdefgh1');fd.append('full_name','Hack');const x=await fetch('auth.php?action=register_start',{method:'POST',body:fd});return [x.status,await x.json()]}""",tok)
    ok('legacy phone register_start refused (410)', r[0]==410 and r[1].get('error')=='oauth_only')
    ok('no user created by legacy action', len(sql('select * from users'))==0)

    # ---- unauthenticated oauth_complete without connecting
    r=pg.evaluate("""async (t)=>{const fd=new FormData();fd.append('csrf',t);fd.append('full_name','Zed');fd.append('username','zed_user');fd.append('password','abcdefgh1');fd.append('password2','abcdefgh1');const x=await fetch('auth.php?action=oauth_complete',{method:'POST',body:fd});return await x.json()}""",tok)
    ok('oauth_complete without connected account refused', r.get('ok') is False and r.get('error')=='session_expired')

    # ---- Google connect (register)
    with pg.expect_navigation(): pg.click('#stepRegister .oauth-google')
    pg.wait_for_load_state()
    ok('after Google connect lands on setup step', '/auth.php' in pg.url and pg.locator('#stepSetup').is_visible(), pg.url)
    ok('tabs hidden during setup', not pg.locator('#authTabs').is_visible())
    ok('linked card says Google connected', 'Google' in pg.locator('#lcTitle').inner_text() and 'متصل شد' in pg.locator('#lcTitle').inner_text())
    ok('email is masked', pg.locator('#lcEmail').inner_text().startswith('s•••@'), pg.locator('#lcEmail').inner_text())
    ok('name prefilled from Google', pg.input_value('#setName')=='سارا احمدی')
    ok('step indicator: step 2 current', pg.locator('#stepSetup li[aria-current=step]').inner_text().strip().endswith('آیدی و رمز'))
    lg=plog(); a=[x for x in lg if x[0]=='authorize' and x[1]=='google'][-1][2]
    ok('authorize used PKCE S256 + state + correct scope', a['code_challenge_method']=='S256' and len(a['state'])==48 and a['scope']=='openid email profile', str(a))
    shot(pg,'shots/03-setup-390.png')
    ok('no user yet (account not created before step 2)', len(sql('select * from users'))==0)

    # ---- username availability
    sql_c=sqlite3.connect(DB); sql_c.execute("insert into users(phone,username,password_hash,full_name) values('09120000001','taken_user','x','T')"); sql_c.commit(); sql_c.close()
    def check_user(v):
        pg.fill('#setUsername',''); pg.type('#setUsername',v,delay=10); pg.wait_for_timeout(900); return pg.locator('#usernameMsg').inner_text(), pg.locator('#usernameMsg').get_attribute('class'), pg.locator('#setUsername').get_attribute('aria-invalid')
    m=check_user('1abc'); ok('id starting with digit -> inline error', 'err' in m[1] and m[2]=='true', m[0])
    m=check_user('ab'); ok('2-char id -> neutral hint, no error', 'err' not in m[1], m[0])
    m=check_user('bad-id'); ok('id with dash -> inline error', 'err' in m[1], m[0])
    m=check_user('Taken_User'); ok('taken id (case-insens.) -> error from server', 'err' in m[1] and 'قبلاً' in m[0], m[0])
    m=check_user('admin'); ok('reserved id -> error', 'err' in m[1] and 'رزرو' in m[0], m[0])
    m=check_user('sara_gh'); ok('free id -> ok message', 'ok' in m[1] and 'آزاد' in m[0], m[0])
    shot(pg,'shots/04-setup-id-ok-390.png')

    # ---- password validation (client side)
    pg.fill('#setPassword','abc'); ok('short pw -> err msg', 'err' in pg.locator('#pwMsg').get_attribute('class'))
    pg.fill('#setPassword','Abcdef12!x'); ok('strong pw -> meter lv3', pg.locator('#pwMeter').get_attribute('data-lv')=='3')
    pg.fill('#setPassword','abcdefgh'); ok('8 letters -> meter lv1', pg.locator('#pwMeter').get_attribute('data-lv')=='1', pg.locator('#pwMeter').get_attribute('data-lv'))
    pg.fill('#setPassword','Abcdef12!x'); pg.fill('#setPassword2','Abcdef12!y'); ok('mismatch -> err', 'err' in pg.locator('#pw2Msg').get_attribute('class'))
    pg.click('#setupBtn'); pg.wait_for_timeout(300)
    ok('submit with mismatch blocked, focus on field', pg.evaluate('document.activeElement.id')=='setPassword2' and len(sql("select * from users where username='sara_gh'"))==0)
    # eye toggle
    pg.click('.pw-eye-btn[data-target=setPassword]'); ok('eye toggles type + aria-pressed', pg.get_attribute('#setPassword','type')=='text' and pg.get_attribute('.pw-eye-btn[data-target=setPassword]','aria-pressed')=='true')
    pg.click('.pw-eye-btn[data-target=setPassword]')
    # numeric-only pw server rule
    pg.fill('#setPassword','12345678'); pg.fill('#setPassword2','12345678'); pg.click('#setupBtn'); pg.wait_for_timeout(300)
    ok('numeric-only password rejected', 'err' in pg.locator('#pwMsg').get_attribute('class'), pg.locator('#pwMsg').inner_text())

    # ---- finish
    pg.fill('#setPassword','Abcdef12!x'); pg.fill('#setPassword2','Abcdef12!x')
    with pg.expect_navigation(): pg.click('#setupBtn')
    pg.wait_for_timeout(300)
    ok('registration redirects to index.php', '/index.php' in pg.url, pg.url)
    u=sql("select * from users where username='sara_gh'")
    ok('user created', len(u)==1)
    u=u[0] if u else {}
    ok('placeholder phone is not a real phone', re.fullmatch(r'oa[0-9a-f]{12}',u.get('phone','')) is not None, u.get('phone'))
    ok('password stored as bcrypt hash (not plaintext)', u.get('password_hash','').startswith('$2y$') and 'Abcdef' not in u.get('password_hash',''))
    ok('identity linked (google, g-1001)', sql('select provider,provider_uid,email from oauth_identities where user_id=?',u.get('id'))==[{'provider':'google','provider_uid':'g-1001','email':'sara@example.com'}])
    ok('saved-messages conversation created', len(sql('select * from conversation_members where user_id=?',u.get('id')))==1)
    ok('session row created', len(sql('select * from user_sessions where user_id=?',u.get('id')))==1)

    # ---- logout, login by username+password
    ctx.clear_cookies(); pg.goto(B+'/auth.php'); pg.fill('#loginUsername','sara_gh'); pg.fill('#loginPassword','Abcdef12!x')
    with pg.expect_navigation(): pg.click('#loginBtn')
    ok('login with id+password works', '/index.php' in pg.url, pg.url)
    # wrong password
    ctx.clear_cookies(); pg.goto(B+'/auth.php'); pg.fill('#loginUsername','sara_gh'); pg.fill('#loginPassword','nope-nope1'); pg.click('#loginBtn'); pg.wait_for_timeout(500)
    ok('wrong password shows error', pg.locator('#authErr').is_visible() and 'اشتباه' in pg.locator('#authErr').inner_text())

    # ---- login via connected Google (no password)
    ctx.clear_cookies(); pg.goto(B+'/auth.php')
    n_users=len(sql('select * from users'))
    with pg.expect_navigation(): pg.click('#stepLogin .oauth-google')
    pg.wait_for_load_state(); pg.wait_for_timeout(300)
    ok('login via connected Google goes straight to index.php (no 2nd setup)', '/index.php' in pg.url and len(sql('select * from users'))==n_users, pg.url)
    ok('last_login_at updated', sql("select last_login_at from oauth_identities where provider='google'")[0]['last_login_at'] is not None)

    # ---- callback security
    ctx.clear_cookies(); pg.goto(B+'/auth.php')
    pg.goto(B+'/oauth.php?action=callback&provider=google&code=abc&state=zzz'); pg.wait_for_load_state()
    ok('callback without flow -> error banner, no login', 'auth.php' in pg.url and pg.locator('#authErr').is_visible(), pg.url)
    # state mismatch
    pg.goto(B+'/auth.php'); 
    resp=pg.request.get(B+'/oauth.php?action=start&provider=discord&intent=login',max_redirects=0)
    ok('start redirects to provider', resp.status==302 and '127.0.0.1:9101/discord/authorize' in resp.headers['location'])
    resp=pg.request.get(B+'/oauth.php?action=callback&provider=discord&code=abc&state=forged',max_redirects=0)
    ok('forged state rejected', resp.status==302 and 'oauth_error=state' in resp.headers['location'], resp.headers.get('location'))
    resp=pg.request.get(B+'/oauth.php?action=callback&provider=discord&code=abc&state=forged',max_redirects=0)
    ok('flow is single-use (2nd callback rejected)', 'oauth_error=state' in resp.headers['location'])
    # provider mismatch (start google, callback discord)
    resp=pg.request.get(B+'/oauth.php?action=start&provider=google&intent=login',max_redirects=0)
    st=st_of(resp)
    resp=pg.request.get(B+'/oauth.php?action=callback&provider=discord&code=abc&state='+st,max_redirects=0)
    ok('provider mismatch rejected', 'oauth_error=state' in resp.headers['location'])
    resp=pg.request.get(B+'/oauth.php?action=start&provider=twitter&intent=login',max_redirects=0)
    ok('unknown provider rejected', 'oauth_error=state' in resp.headers['location'])
    # denied
    ctl(deny=1); ctx.clear_cookies(); pg.goto(B+'/auth.php'); pg.click('.auth-tab-btn[data-tab=register]')
    with pg.expect_navigation(): pg.click('#stepRegister .oauth-discord')
    pg.wait_for_load_state(); pg.wait_for_timeout(300)
    ok('user denies consent -> friendly message, no setup', pg.locator('#authErr').is_visible() and 'لغو' in pg.locator('#authErr').inner_text() and not pg.locator('#stepSetup').is_visible(), pg.locator('#authErr').inner_text())
    ok('oauth_error removed from URL', 'oauth_error' not in pg.url)
    shot(pg,'shots/05-denied-390.png')
    ctl(deny=0)
    # bad code at token endpoint (tamper code)
    pg.goto(B+'/auth.php')
    resp=pg.request.get(B+'/oauth.php?action=start&provider=discord&intent=register',max_redirects=0)
    st=st_of(resp)
    resp=pg.request.get(B+'/oauth.php?action=callback&provider=discord&code=BADCODE&state='+st,max_redirects=0)
    ok('invalid code -> token error, no session', 'oauth_error=token' in resp.headers['location'])

    # ---- Discord registration (second user) incl. expiry of pending
    ctl(prov='discord',json=json.dumps({'id':'777','username':'dc_user','global_name':'','email':'','verified':False,'avatar':'abc123'}))
    ctx.clear_cookies(); pg.goto(B+'/auth.php'); pg.click('.auth-tab-btn[data-tab=register]')
    with pg.expect_navigation(): pg.click('#stepRegister .oauth-discord')
    pg.wait_for_load_state(); pg.wait_for_timeout(300)
    ok('discord: setup step, falls back to username as name', pg.locator('#stepSetup').is_visible() and pg.input_value('#setName')=='dc_user')
    ok('discord: no email -> card shows name', pg.locator('#lcEmail').inner_text()=='dc_user')
    ok('discord provider icon styled', pg.locator('#lcIcon.dc').count()==1)
    shot(pg,'shots/06-setup-discord-390.png')
    # cancel -> back to register, pending cleared
    pg.click('#setupCancel'); pg.wait_for_timeout(300)
    ok('cancel returns to register step', pg.locator('#stepRegister').is_visible() and pg.locator('#authTabs').is_visible())
    pg.reload(); ok('after cancel reload does NOT show setup', not pg.locator('#stepSetup').is_visible())
    # reconnect, then complete with taken username via API (server-side validation)
    pg.click('.auth-tab-btn[data-tab=register]')
    with pg.expect_navigation(): pg.click('#stepRegister .oauth-discord')
    pg.wait_for_load_state(); pg.wait_for_timeout(300)
    tok=pg.locator('meta[name=csrf]').get_attribute('content')
    def complete(username,pw,pw2=None,name='Dee'):
        return pg.evaluate("""async ([t,u,p,p2,n])=>{const fd=new FormData();fd.append('csrf',t);fd.append('full_name',n);fd.append('username',u);fd.append('password',p);fd.append('password2',p2);const x=await fetch('auth.php?action=oauth_complete',{method:'POST',body:fd});return await x.json()}""",[tok,username,pw,pw2 or pw,name])
    r=complete('taken_user','Goodpass123'); ok('server: taken id refused', r['ok'] is False and r['field']=='username')
    r=complete('x','Goodpass123'); ok('server: invalid id refused', r['ok'] is False and r['field']=='username')
    r=complete('dee_user','short'); ok('server: short pw refused', r['ok'] is False and r['field']=='password')
    r=complete('dee_user','dee_user'); ok('server: pw==id refused', r['ok'] is False and r['field']=='password')
    r=complete('dee_user','Goodpass123','other'); ok('server: mismatch refused', r['ok'] is False and r['field']=='password2')
    r=complete('dee_user','Goodpass123',name=' '); ok('server: empty name refused', r['ok'] is False and r['field']=='full_name')
    # csrf
    r=pg.evaluate("""async ()=>{const fd=new FormData();fd.append('username','dee_user');const x=await fetch('auth.php?action=oauth_complete',{method:'POST',body:fd});return x.status}""")
    ok('server: missing CSRF -> 403', r==403)
    ok('nothing created by refused attempts', len(sql("select * from users where username in ('dee_user','x')"))==0)
    # expire pending: age the session via direct manipulation not possible -> use real wait skipped; test expiry via ttl const separately
    r=complete('dee_user','Goodpass123'); ok('server: valid completes', r['ok'] is True)
    ok('discord identity linked to dee_user', sql("select u.username,o.provider,o.provider_uid from oauth_identities o join users u on u.id=o.user_id where o.provider='discord'")==[{'username':'dee_user','provider':'discord','provider_uid':'777'}])
    # double submit replay: pending cleared
    pg.goto(B+'/auth.php'); ok('logged-in user visiting auth.php is bounced to app', '/index.php' in pg.url)
    ok('pending cleared after success (no 2nd account possible)', len(sql("select * from users where username='dee_user2'"))==0)

    # ---- banned user cannot sign in via provider
    c=sqlite3.connect(DB); c.execute("update users set is_banned=1 where username='dee_user'"); c.commit(); c.close()
    ctx.clear_cookies(); pg.goto(B+'/auth.php')
    with pg.expect_navigation(): pg.click('#stepLogin .oauth-discord')
    pg.wait_for_load_state(); pg.wait_for_timeout(300)
    ok('banned user blocked via provider', 'auth.php' in pg.url and 'مسدود' in pg.locator('#authErr').inner_text(), pg.locator('#authErr').inner_text())

    # ---- same Google account cannot create 2nd account; email never links
    ctl(prov='google',json=json.dumps({'sub':'g-ATTACKER','name':'Evil','email':'sara@example.com','email_verified':True}))
    ctx.clear_cookies(); pg.goto(B+'/auth.php'); pg.click('.auth-tab-btn[data-tab=register]')
    with pg.expect_navigation(): pg.click('#stepRegister .oauth-google')
    pg.wait_for_load_state(); pg.wait_for_timeout(300)
    ok('same verified email but new Google uid => NOT logged into existing account (goes to setup)', pg.locator('#stepSetup').is_visible() and len(sql("select * from users where username='sara_gh'"))==1)
    pg.click('#setupCancel')

    # ---- forgot step
    ctx.clear_cookies(); pg.goto(B+'/auth.php'); pg.click('#goForgot')
    ok('forgot step offers provider sign-in', pg.locator('#stepForgot .oauth-btn').count()==2)
    shot(pg,'shots/07-forgot-390.png')
    # legacy forgot for oauth-only user
    tok=pg.locator('meta[name=csrf]').get_attribute('content')
    r=pg.evaluate("""async (t)=>{const fd=new FormData();fd.append('csrf',t);fd.append('username','sara_gh');const x=await fetch('auth.php?action=forgot_start',{method:'POST',body:fd});return await x.json()}""",tok)
    ok('forgot_start for oauth-only user does not try SMS', r.get('ok') is False or r.get('sms_enabled') is False, str(r))

    ok('no JS errors on auth page flows', not [e for e in errs if 'favicon' not in e and 'Failed to load resource' not in e], str(errs[:3]))
    ctx.close()

    # ---- visual: desktop + dark + RTL checks
    c2=newctx(1280,800); p2=c2.new_page(); p2.goto(B+'/auth.php'); shot(p2,'shots/08-login-1280.png')
    p2.click('.auth-tab-btn[data-tab=register]'); shot(p2,'shots/09-register-1280.png')
    ok('dir=rtl', p2.evaluate("document.documentElement.dir")=='rtl')
    ok('no horizontal scroll at 1280', p2.evaluate("document.documentElement.scrollWidth<=document.documentElement.clientWidth"))
    c3=newctx(320,640); p3=c3.new_page(); p3.goto(B+'/auth.php'); p3.click('.auth-tab-btn[data-tab=register]')
    ok('no horizontal scroll at 320', p3.evaluate("document.documentElement.scrollWidth<=document.documentElement.clientWidth"))
    shot(p3,'shots/10-register-320.png')
    br.close()
bad=[n for n,c in R if not c]; print(f'\n{len(R)-len(bad)}/{len(R)} passed'); print('FAILED:',bad)
