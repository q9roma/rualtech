"""Isolated real VVP/Icecat benchmark. No DB client, assignment or publication."""
import sys,json,time,shutil,hashlib,subprocess,urllib.request
from pathlib import Path
from collections import Counter
PROJECT=Path(__file__).resolve().parent.parent
ROOT=PROJECT/'storage/app/private/photo-benchmark-20261115'
LIVE=PROJECT/'storage/app/private'
def write(path,data):
 temp=path.with_suffix('.tmp');temp.write_text(json.dumps(data,ensure_ascii=False,indent=2),encoding='utf-8')
 for attempt in range(100):
  try:temp.replace(path);return
  except PermissionError:time.sleep(0.05)
 raise PermissionError('Report file remained locked: '+str(path))
def child(index):
 import catalog_photo_task as task
 product=json.loads((ROOT/'input.json').read_text(encoding='utf-8'))[index]
 task.BASE=ROOT/'private';task.MEDIA=task.BASE/'catalog-media-queue/media';task.MEDIA.mkdir(parents=True,exist_ok=True)
 settings=task.BASE/'catalog-automation/sources.json';settings.parent.mkdir(parents=True,exist_ok=True)
 source=LIVE/'catalog-automation/sources.json';write(settings,{'media_feeds':json.loads(source.read_text(encoding='utf-8')).get('media_feeds',[])} if source.exists() else {'media_feeds':[]})
 review=LIVE/'catalog-automation/photo-quality/review.json'
 if review.exists():
  target=task.BASE/'catalog-automation/photo-quality/review.json';target.parent.mkdir(parents=True,exist_ok=True)
  if not target.exists():shutil.copyfile(review,target)
 cache=LIVE/'catalog-automation/icecat-full'/f"{product['id']}.json"
 if cache.exists():
  target=task.BASE/'catalog-automation/icecat-full'/cache.name;target.parent.mkdir(parents=True,exist_ok=True)
  if not target.exists():shutil.copyfile(cache,target)
 metrics={'icecat_external':0,'icecat_request_cache':0,'image_external':0,'image_cache':0,'successful_image_downloads':0,'http_statuses':{},'icecat_product_cache':0}
 original_request=task.request
 def request(params):
  key=hashlib.sha256(json.dumps(params,sort_keys=True).encode()).hexdigest();path=ROOT/'request-cache'/f'{key}.json';path.parent.mkdir(exist_ok=True)
  if path.exists():metrics['icecat_request_cache']+=1;return json.loads(path.read_text())
  metrics['icecat_external']+=1;code,body=original_request(params);metrics['http_statuses'][str(code)]=metrics['http_statuses'].get(str(code),0)+1
  if code not in (0,429) and code<500:write(path,[code,body])
  return code,body
 task.request=request
 original_icecat=task.icecat
 def icecat(p):
  before=metrics['icecat_external']+metrics['icecat_request_cache'];value=original_icecat(p)
  if before==metrics['icecat_external']+metrics['icecat_request_cache']:metrics['icecat_product_cache']+=1
  return value
 task.icecat=icecat
 original_image=task.image
 def image(url):
  key=hashlib.sha256(url.encode()).hexdigest()
  for rel in [Path('catalog-media-queue/media')/f'{key}.json',Path('catalog-automation/photo-quality/requests')/f'{key}.json']:
   live=LIVE/rel;target=task.BASE/rel
   if live.exists() and not target.exists():
    meta=json.loads(live.read_text(encoding='utf-8'));file=meta.get('file','')
    if file and Path(file).name==file:
     for source_dir in ['catalog-media-queue/media','catalog-automation/photo-quality/media']:
      src=LIVE/source_dir/file
      if src.is_file():shutil.copyfile(src,task.MEDIA/file);target.parent.mkdir(parents=True,exist_ok=True);shutil.copyfile(live,target);break
  before=metrics['image_external'];started=time.monotonic();value=original_image(url)
  metrics['successful_image_downloads' if metrics['image_external']>before else 'image_cache']+=1
  value['benchmark_seconds']=time.monotonic()-started;return value
 task.image=image
 original_open=urllib.request.OpenerDirector.open
 def counted_open(self,url,*args,**kwargs):
  address=url.full_url if hasattr(url,'full_url') else str(url)
  if any(host in address for host in ['images.vvpgroup.com','images.icecat.biz']):metrics['image_external']+=1
  return original_open(self,url,*args,**kwargs)
 urllib.request.OpenerDirector.open=counted_open
 started=time.monotonic()
 try:result=task.run(product)
 except Exception as error:result={'status':'error','images':[],'errors':[str(error)]}
 write(ROOT/'results'/f'{index:04d}.json',{'id':product['id'],'category':product.get('category'),'seconds':time.monotonic()-started,'metrics':metrics,'result':result})
def main():
 (ROOT/'results').mkdir(parents=True,exist_ok=True);products=json.loads((ROOT/'input.json').read_text(encoding='utf-8'));started=time.time()
 previous=ROOT/'progress.json'
 if previous.exists():started=json.loads(previous.read_text(encoding='utf-8')).get('started_epoch',started)
 for index,product in enumerate(products):
  target=ROOT/'results'/f'{index:04d}.json'
  if target.exists() and index<len(products)-1:continue
  if not target.exists():
   begin=time.monotonic()
   try:subprocess.run([sys.executable,__file__,'--child',str(index)],cwd=PROJECT,timeout=120,check=True,stdout=subprocess.DEVNULL,stderr=subprocess.PIPE)
   except subprocess.TimeoutExpired:write(target,{'id':product['id'],'category':product.get('category'),'seconds':time.monotonic()-begin,'metrics':{},'result':{'status':'timeout','images':[]}})
   except Exception as error:write(target,{'id':product['id'],'category':product.get('category'),'seconds':time.monotonic()-begin,'metrics':{},'result':{'status':'error','error':str(error),'images':[]}})
  rows=[json.loads(p.read_text(encoding='utf-8')) for p in sorted((ROOT/'results').glob('*.json'))]
  counts=Counter(r['result']['status'] for r in rows);metrics={key:sum(r['metrics'].get(key,0) for r in rows) for key in ['icecat_external','icecat_request_cache','icecat_product_cache','image_external','image_cache','successful_image_downloads']};elapsed=time.time()-started
  report={'started_epoch':started,'completed':len(rows),'total':len(products),'wall_seconds':elapsed,'products_per_minute':len(rows)*60/elapsed,'counts':dict(counts),'found_products':sum(bool(r['result'].get('images')) for r in rows),'candidate_images':sum(len(r['result'].get('images',[])) for r in rows),'metrics':metrics,'summed_task_seconds':sum(r['seconds'] for r in rows),'parallelism':1,'finished':len(rows)==len(products),'category_counts':dict(Counter(r['category'] or 'Р‘РµР· РєР°С‚РµРіРѕСЂРёРё' for r in rows))}
  write(previous,report)
  if (index+1)%25==0:print(json.dumps(report,ensure_ascii=False),flush=True)
  if rows[-1]['metrics'].get('http_statuses',{}).get('429'):time.sleep(60)
 write(ROOT/'report.json',report)
if __name__=='__main__':
 if '--child' in sys.argv:child(int(sys.argv[-1]))
 else:main()
