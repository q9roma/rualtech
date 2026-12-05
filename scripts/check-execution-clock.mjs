import assert from 'node:assert/strict';
import {captureExecutionTiming as capture, readExecutionClock as read, acceptExecutionTiming as accept} from '../resources/js/lib/catalog-execution-clock.ts';
const base={id:'one',conversation_id:'a',status:'running',terminal:false,created_at:'2026-11-16T10:00:00Z',queued_at:'2026-11-16T10:00:05Z',started_at:'2026-11-16T10:00:20Z',expires_at:Date.parse('2026-11-16T10:12:00Z')/1000};
const sample=capture(base,'Mon, 16 Nov 2026 10:01:00 GMT',1000,0);
assert.deepEqual(read(sample,'a','one',1000),{phase:'running',seconds:40}); // reload, skewed local clock
assert.equal(read(sample,'a','one',6000).seconds,45);
assert.equal(read(sample,'b','one',6000).seconds,null); // switching chats
assert.equal(read(sample,'a','two',6000).seconds,null); // new job cannot inherit duration
assert.equal(read(sample,'a','one',1000).seconds,40); // return to original chat
const queue=capture({...base,status:'queued',started_at:null},'Mon, 16 Nov 2026 10:00:15 GMT',1000);
assert.deepEqual(read(queue,'a','one',1000),{phase:'queued',seconds:10});
assert.equal(read(accept(queue,sample),'a','one',1000).seconds,40);
assert.equal(accept(sample,queue),sample); // delayed queue response
assert.deepEqual(read(capture({...base,started_at:null},null,1000,Date.parse('2026-11-16T10:01:00Z')),'a','one',1000),{phase:'running',seconds:null});
assert.equal(read(capture(base,null,1000,0),'a','one',1000).seconds,0); // never negative
assert.equal(read(sample,'a','one',17000).phase,'verifying');
assert.equal(read(sample,'a','one',99000).seconds,55); // offline timer stops growing
const expired=capture({...base,expires_at:Date.parse('2026-11-16T10:01:02Z')/1000},'Mon, 16 Nov 2026 10:01:00 GMT',1000);
assert.deepEqual(read(expired,'a','one',5000),{phase:'verifying',seconds:42});
for(const status of ['completed','failed','cancelled','expired']){
 const done=capture({...base,status,terminal:true,finished_at:'2026-11-16T10:00:50Z'},null,2000);
 assert.deepEqual(read(done,'a','one',999999),{phase:'terminal',seconds:30});
 assert.equal(accept(done,sample),done);
}
const newJob=capture({...base,id:'two',started_at:'2026-11-16T10:01:00Z'},'Mon, 16 Nov 2026 10:01:00 GMT',3000);
assert.equal(read(accept(sample,newJob),'a','two',3000).seconds,0);
assert.equal(capture({...base,server_now:'2026-11-16T10:01:00Z'},null,1000,0).serverNow,sample.serverNow);
console.log('Execution clock checks passed');
