import json, hashlib, base64, secrets
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse, parse_qs
IDENT = {'google': {'sub':'g-1001','name':'سارا احمدی','email':'sara@example.com','email_verified':True},
         'discord': {'id':'555000111','username':'sara_dc','global_name':'Sara DC','email':'sara@dc.example','verified':True,'avatar':None}}
CODES = {}; TOKENS = {}; LOG = []; STATE={'deny':False}
class H(BaseHTTPRequestHandler):
    def log_message(self,*a): pass
    def _j(self, code, obj):
        b=json.dumps(obj).encode(); self.send_response(code); self.send_header('Content-Type','application/json'); self.send_header('Content-Length',str(len(b))); self.end_headers(); self.wfile.write(b)
    def do_GET(self):
        u=urlparse(self.path); q={k:v[0] for k,v in parse_qs(u.query).items()}; p=u.path.strip('/').split('/')
        if p[0]=='ctl':
            if 'prov' in q: IDENT[q['prov']]=json.loads(q['json'])
            if 'deny' in q: STATE['deny']= q['deny']=='1'
            return self._j(200,{'ok':1})
        if p[0]=='log': return self._j(200,LOG)
        prov,ep=p[0],p[1]
        if ep=='authorize':
            LOG.append(['authorize',prov,q])
            if q.get('client_id') not in ('gid','did'): return self._j(400,{'e':'bad client'})
            if q.get('response_type')!='code' or q.get('code_challenge_method')!='S256' or not q.get('code_challenge'): return self._j(400,{'e':'no pkce'})
            code=secrets.token_hex(8); CODES[code]=(prov,q['code_challenge'],q['redirect_uri'])
            tail=('error=access_denied&state=' if STATE['deny'] else 'code='+code+'&state=')+q['state']
            loc=q['redirect_uri']+('&' if '?' in q['redirect_uri'] else '?')+tail
            self.send_response(302); self.send_header('Location',loc); self.end_headers(); return
        if ep=='userinfo':
            t=self.headers.get('Authorization','').replace('Bearer ','')
            if t not in TOKENS: return self._j(401,{'e':'bad token'})
            return self._j(200,IDENT[TOKENS[t]])
        self._j(404,{})
    def do_POST(self):
        u=urlparse(self.path); p=u.path.strip('/').split('/'); n=int(self.headers.get('Content-Length',0)); body={k:v[0] for k,v in parse_qs(self.rfile.read(n).decode()).items()}
        prov,ep=p[0],p[1]
        if ep=='token':
            LOG.append(['token',prov,{k:v for k,v in body.items() if k!='client_secret'}])
            rec=CODES.pop(body.get('code'),None)
            sec={'google':('gid','gsecret'),'discord':('did','dsecret')}[prov]
            if not rec or rec[0]!=prov or (body.get('client_id'),body.get('client_secret'))!=sec: return self._j(400,{'error':'invalid_grant'})
            ch=base64.urlsafe_b64encode(hashlib.sha256(body.get('code_verifier','').encode()).digest()).decode().rstrip('=')
            if ch!=rec[1] or body.get('redirect_uri')!=rec[2]: return self._j(400,{'error':'pkce/redirect mismatch'})
            t=secrets.token_hex(10); TOKENS[t]=prov; return self._j(200,{'access_token':t,'token_type':'Bearer'})
        self._j(404,{})
ThreadingHTTPServer(('127.0.0.1',9101),H).serve_forever()
