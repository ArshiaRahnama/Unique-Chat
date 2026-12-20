import sqlite3, json
from playwright.sync_api import sync_playwright
B='http://127.0.0.1:8081'; DB='/tmp/claude-0/-home-claude/df465dd7-36e6-5751-8229-223289b75ad1/scratchpad/t/test.sqlite'
R=[]
def ok(n,c,i=''): R.append(c); print('PASS' if c else 'FAIL',n,i)
def sql(q,*a):
    c=sqlite3.connect(DB); c.row_factory=sqlite3.Row; r=[dict(x) for x in c.execute(q,a).fetchall()]; c.close(); return r
with sync_playwright() as pw:
    br=pw.chromium.launch(); c=br.new_context(viewport={'width':390,'height':844}); p=c.new_page()
    p.goto(B+'/auth.php'); p.fill('#loginUsername','sara_gh'); p.fill('#loginPassword','Abcdef12!x')
    with p.expect_navigation(): p.click('#loginBtn')
    p.wait_for_timeout(1200)
    ok('settings has 2 provider rows', p.locator('[data-oauth-row]').count()==2)
    ok('google row shows email + unlink btn', 'sara@example.com' in p.locator('[data-oauth-row=google]').inner_text() and p.locator('.oauth-unlink[data-provider=google]').count()==1)
    ok('discord row has "اتصال" link w/ csrf token', p.locator('[data-oauth-row=discord] a').count()==1 and 't=' in p.locator('[data-oauth-row=discord] a').get_attribute('href'))
    ok('phone field hidden for oauth account', p.locator('input[disabled][value^=oa]').count()==0)
    ok('2FA SMS row hidden for oauth account', p.locator('#open2faBtn').count()==0)
    csrf=p.locator('meta[name=csrf]').get_attribute('content')
    def act(a,**d):
        return p.evaluate("""async ([a,t,d])=>{const fd=new FormData();fd.append('csrf',t);for(const k in d)fd.append(k,d[k]);const x=await fetch('index.php?action='+a,{method:'POST',body:fd});return await x.json()}""",[a,csrf,d])
    r=act('change_password',current='wrong',password='Newpass12345',password2='Newpass12345'); ok('change pw: wrong current refused', r['ok'] is False and r['field']=='current')
    r=act('change_password',current='Abcdef12!x',password='short',password2='short'); ok('change pw: weak refused', r['ok'] is False and r['field']=='password')
    r=act('change_password',current='Abcdef12!x',password='Newpass12345',password2='Nope'); ok('change pw: mismatch refused', r['ok'] is False and r['field']=='password2')
    # second device
    c2=br.new_context(); p2=c2.new_page(); p2.goto(B+'/auth.php'); p2.fill('#loginUsername','sara_gh'); p2.fill('#loginPassword','Abcdef12!x')
    with p2.expect_navigation(): p2.click('#loginBtn')
    n_before=len(sql('select * from user_sessions where user_id=(select id from users where username="sara_gh")'))
    r=act('change_password',current='Abcdef12!x',password='Newpass12345',password2='Newpass12345'); ok('change pw: success', r['ok'] is True, str(r))
    n_after=len(sql('select * from user_sessions where user_id=(select id from users where username="sara_gh")'))
    ok('other sessions revoked, current kept', n_before>=2 and n_after==1, f'{n_before}->{n_after}')
    # old password no longer works, new works
    c3=br.new_context(); p3=c3.new_page(); p3.goto(B+'/auth.php'); p3.fill('#loginUsername','sara_gh'); p3.fill('#loginPassword','Abcdef12!x'); p3.click('#loginBtn'); p3.wait_for_timeout(500)
    ok('old password rejected', p3.locator('#authErr').is_visible())
    p3.fill('#loginPassword','Newpass12345')
    with p3.expect_navigation(): p3.click('#loginBtn')
    ok('new password accepted', '/index.php' in p3.url)
    # unlink
    r=act('oauth_unlink',provider='google',current='bad'); ok('unlink: wrong pw refused', r['ok'] is False)
    r=act('oauth_unlink',provider='twitter',current='Newpass12345'); ok('unlink: bad provider refused', r['ok'] is False)
    r=act('oauth_unlink',provider='google',current='Newpass12345'); ok('unlink: ok with pw', r['ok'] is True and len(sql("select * from oauth_identities where provider='google' and provider_uid='g-1001'"))==0)
    # after unlink, google login for that identity -> becomes a *new* account setup (not old account)
    c4=br.new_context(); p4=c4.new_page(); p4.goto(B+'/auth.php')
    with p4.expect_navigation(): p4.click('#stepLogin .oauth-google')
    p4.wait_for_load_state(); p4.wait_for_timeout(300)
    ok('unlinked google no longer logs into old account', p4.locator('#stepSetup').is_visible() or p4.locator('#authErr').is_visible(), p4.url)
    # link flow: sara links Google again from settings
    p.goto(B+'/index.php'); p.wait_for_timeout(800)
    href=p.locator('[data-oauth-row=google] a').get_attribute('href')
    ok('google row now offers "اتصال"', href is not None)
    resp=p.request.get(B+'/oauth.php?action=start&provider=google&intent=link&t=WRONG',max_redirects=0)
    ok('link start with wrong csrf rejected', 'oauth_error=state' in resp.headers['location'])
    with p.expect_navigation(): p.goto(B+'/'+href)
    p.wait_for_timeout(600)
    ok('link flow returns to index with linked=… and identity restored', len(sql("select * from oauth_identities where provider='google' and provider_uid='g-1001' and user_id=(select id from users where username='sara_gh')"))==1, p.url)
    # linking an identity owned by someone else is refused
    import urllib.request, urllib.parse
    urllib.request.urlopen('http://127.0.0.1:9101/ctl?prov=discord&json='+urllib.parse.quote(json.dumps({'id':'777','username':'dc_user','global_name':'x','email':'','verified':False,'avatar':None}))).read()
    p.goto(B+'/index.php'); p.wait_for_timeout(500)
    href=p.locator('[data-oauth-row=discord] a').get_attribute('href')
    p.goto(B+'/'+href); p.wait_for_timeout(600)
    ok('cannot link identity already owned by another user', len(sql("select * from oauth_identities where provider='discord' and provider_uid='777' and user_id=(select id from users where username='sara_gh')"))==0)
    p.goto(B+'/index.php'); p.wait_for_timeout(1000)
    p.evaluate("document.querySelector('[data-oauth-row]').scrollIntoView()")
    el=p.locator('[data-oauth-row]').first
    # make settings visible for screenshot
    p.screenshot(path='shots/11-settings.png')
    br.close()
print(sum(R),'/',len(R))
