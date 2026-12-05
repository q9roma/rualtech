"""Summarize isolated real benchmark without touching catalog data."""
import json,time,statistics
from pathlib import Path
from collections import Counter,defaultdict
root=Path(__file__).resolve().parent.parent/'storage/app/private/photo-benchmark-20261115'
files=sorted((root/'results').glob('*.json'));rows=[json.loads(p.read_text(encoding='utf-8')) for p in files]
progress=json.loads((root/'progress.json').read_text(encoding='utf-8'));sample=json.loads((root/'sample.json').read_text(encoding='utf-8'))
categories={};http=Counter();sources=Counter();errors=Counter()
for row in rows:
 result=row['result'];category=row.get('category') or 'Uncategorized';summary=categories.setdefault(category,{'total':0,'found':0,'ready':0,'not_found':0,'review':0,'errors_or_restricted':0})
 summary['total']+=1;summary['found']+=bool(result.get('images'));status=result['status']
 if status in ('ready','not_found','review'):summary[status]+=1
 else:summary['errors_or_restricted']+=1
 http.update(row['metrics'].get('http_statuses',{}))
 for source in result.get('sources',[]):sources[(source['source'],source['status'])]+=1
 for error in result.get('errors',[]):errors[error]+=1
 for image in result.get('images',[]):sources[('images',image.get('source','unknown'))]+=1
seconds=sorted(row['seconds'] for row in rows)
# The one interrupted report write happened after result 0302. Resume starts at 0303;
# subtract that task's measured work to estimate the idle gap (including launch overhead).
pause=max(0,(root/'results/0303.json').stat().st_mtime-json.loads((root/'results/0303.json').read_text(encoding='utf-8'))['seconds']-(root/'results/0302.json').stat().st_mtime) if (root/'results/0303.json').exists() else 0
summary={**progress,'sample':sample,'http_statuses':dict(http),'source_results':[{'source':k[0],'status':k[1],'count':v} for k,v in sources.items()],'category_results':categories,'task_seconds':{'median':statistics.median(seconds),'p95':seconds[min(len(seconds)-1,int(len(seconds)*.95))],'max':max(seconds)},'interruption_seconds_approx':pause,'wall_without_interruption_seconds_approx':max(0,progress['wall_seconds']-pause),'error_messages':dict(errors),'metrics_incomplete_tasks':sum(not bool(row.get('metrics')) for row in rows),'business_mutations':{'assigned':0,'published':0,'catalog_database_writes':0},'notes':['Sequential real VVP/Icecat pipeline, with existing caches enabled; this is not 1000 uncached external requests.','VVP matching uses the existing local supplier feed.','ready/review are isolated search classifications, never product assignment.','No automatic source retries; temporary source failures are recorded.','Wall time includes the report-write interruption. Pause subtraction is approximate.','Request and download counters exclude partial activity inside tasks killed by the outer timeout; those counters are lower bounds when metrics_incomplete_tasks is nonzero.']}
(root/'summary.json').write_text(json.dumps(summary,ensure_ascii=False,indent=2),encoding='utf-8')
print(json.dumps({k:summary[k] for k in ['completed','total','finished','wall_seconds','interruption_seconds_approx','counts','found_products','metrics','http_statuses','source_results','task_seconds']},ensure_ascii=False,indent=2))
