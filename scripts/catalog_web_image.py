"""Public HTTPS image fetch with DNS pinning; uses the existing catalog quality audit."""
import hashlib,http.client,ipaddress,json,socket,ssl,sys,urllib.parse
from pathlib import Path
from audit_catalog_photos import inspect

def target(url):
 p=urllib.parse.urlsplit(url)
 if p.scheme!='https' or not p.hostname or p.username or p.password or p.port not in (None,443):raise ValueError('Only public HTTPS images are allowed')
 addresses={row[4][0] for row in socket.getaddrinfo(p.hostname,443,type=socket.SOCK_STREAM)}
 if not addresses or any(not ipaddress.ip_address(a).is_global for a in addresses):raise ValueError('Non-public image address')
 return p,sorted(addresses)[0]

class Pinned(http.client.HTTPSConnection):
 def __init__(self,host,address):super().__init__(host,timeout=15,context=ssl.create_default_context());self.address=address
 def connect(self):
  raw=socket.create_connection((self.address,443),self.timeout)
  self.sock=self._context.wrap_socket(raw,server_hostname=self.host)

def download(url):
 for redirects in range(4):
  p,address=target(url);connection=Pinned(p.hostname,address)
  try:
   connection.request('GET',urllib.parse.urlunsplit(('', '',p.path or '/',p.query,'')),headers={'User-Agent':'AltechCatalogImages/1.0','Accept':'image/jpeg,image/png,image/webp'})
   response=connection.getresponse()
   if response.status in (301,302,303,307,308):
    url=urllib.parse.urljoin(url,response.getheader('Location',''));continue
   if response.status!=200:raise ValueError('Image HTTP '+str(response.status))
   if response.getheader('Content-Type','').split(';')[0] not in ('image/jpeg','image/png','image/webp','application/octet-stream'):raise ValueError('Unexpected image MIME')
   raw=response.read(15_000_001)
   if len(raw)>15_000_000:raise ValueError('Image exceeds 15 MB')
   return raw
  finally:connection.close()
 raise ValueError('Too many image redirects')

def run(url,directory):
 directory=Path(directory);directory.mkdir(parents=True,exist_ok=True)
 raw=download(url);meta={**inspect(raw),'url':url}
 (directory/meta['file']).write_bytes(raw)
 return meta
if __name__=='__main__':
 try:print(json.dumps(run(sys.argv[1],sys.argv[2])))
 except Exception as error:print(json.dumps({'error':str(error)}));sys.exit(1)
