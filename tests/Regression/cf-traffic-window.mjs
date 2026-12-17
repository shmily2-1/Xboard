// Node 24, in-memory SQLite and simulated time. No network or production credentials.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { DatabaseSync } from 'node:sqlite';
import worker, { TrafficWindow } from '../../plugins/CfNodeManager/resources/worker/edgetunnel.worker.js';

const start = Date.parse('2026-12-17T23:50:00+08:00');
function fixture(t) {
    t.mock.timers.enable({apis:['Date','setTimeout'], now:start});
    const db = new DatabaseSync(':memory:');
    t.after(() => db.close());
    let due = null, instance;
    const pending = [], sent = [], deposits = [];
    const ctx = {
        waitUntil(p) { pending.push(p); },
        blockConcurrencyWhile: fn => fn(),
        storage: {
            getAlarm: async () => due,
            setAlarm: async at => { due = at; },
            sql: { exec(sql, ...args) {
                const result = db.prepare(sql).all(...args);
                return {toArray: () => result};
            } },
        },
    };
    const env = {XB_NODE_ID:'17', XB_TRAFFIC_FLUSH_INTERVAL:'600', XB_METER: {
        idFromName: n => n,
        get(name) {
            assert.equal(name, 'traffic:17');
            return {fetch: async (_, {body}) => {
                const event = JSON.parse(body);
                deposits.push(event);
                return instance.fetch({json: async () => event});
            }};
        },
    }};
    function reopen() {
        instance = new TrafficWindow(ctx, env);
        instance.send = async w => { sent.push(structuredClone(w.pending)); return true; };
    }
    reopen();
    async function flush() { while (pending.length) await Promise.all(pending.splice(0)); }
    return {
        sent, deposits, reopen, flush, db,
        open(uid) {
            const m = {env,ctx,uid,up:0,down:0};
            TrafficWindow.register(m);
            return m;
        },
        get instance() { return instance; },
        get due() { return due; },
        async fire(at) {
            t.mock.timers.tick(at - Date.now());
            await flush();
            if (due !== null && due <= Date.now()) { due = null; await instance.alarm(); }
        },
    };
}

test('short connections survive a cold start; duplicate events and duplicate closes are harmless', async t => {
    const f=fixture(t);
    for (const size of [11,22]) {
        const m=f.open(7);
        TrafficWindow.count(m,'up',size);
        TrafficWindow.close(m); TrafficWindow.close(m);
        await f.flush();
    }
    assert.equal(f.sent.length,0);
    assert.equal(f.due,start+605000);
    await f.instance.fetch({json:async()=>f.deposits[0]});
    f.reopen();
    await f.fire(start+605000);
    assert.deepEqual(f.sent[0].traffic,{7:[33,0]});
    assert.ok(f.sent[0].batch.startsWith('cfw1-'+start/1000+'-600-'));
    await f.fire(start+3*86400000);
    assert.equal(f.sent.length,1);
    assert.equal(f.db.prepare('SELECT COUNT(*) AS n FROM windows').get().n,0);
});
test('three aligned windows; running connection + short connections; no traffic means no push', async t => {
    const f=fixture(t);
    await f.fire(start+120000);
    const long=f.open(7);
    for (let i=0; i<3; i++) {
        TrafficWindow.count(long,'down',100+i);
        const other=f.open(8);
        TrafficWindow.count(other,'up',25+i);
        TrafficWindow.close(other);
        await f.flush();
        await f.fire(start+i*600000+450000);
        assert.equal(f.sent.length,i);
        TrafficWindow.count(long,'up',1);
        await f.fire(start+(i+1)*600000);
        await f.fire(start+(i+1)*600000+5000);
        assert.deepEqual(f.sent[i].traffic,{7:[1,100+i],8:[25+i,0]});
        assert.ok(f.sent[i].batch.startsWith('cfw1-'+(start/1000+i*600)+'-600-'));
    }
    TrafficWindow.close(long);await f.flush();
    await f.fire(start+2405000);
    assert.equal(f.sent.length,3);
});

test('late data during I/O is separate; replay keeps the exact same ID and bytes', async t => {
    const f=fixture(t);
    const m=f.open(7);TrafficWindow.count(m,'up',10);TrafficWindow.close(m);await f.flush();
    let sealed;
    f.instance.send=async w=>{
        sealed=structuredClone(w.pending);
        const extra={...f.deposits[0],up:4,id:crypto.randomUUID()};
        await f.instance.fetch({json:async()=>extra});
        return false;
    };
    await f.fire(start+605000);
    f.reopen();
    await f.fire(start+625000);
    assert.equal(f.sent[0].batch,sealed.batch);
    assert.deepEqual(f.sent[0].traffic,{7:[10,0]});
    await f.fire(start+625500);
    assert.deepEqual(f.sent[1].traffic,{7:[4,0]});
    assert.notEqual(f.sent[1].batch,sealed.batch);
});

test('a delayed timer cannot charge new bytes to yesterday',async t=>{
    const f=fixture(t);
    const m=f.open(7);TrafficWindow.count(m,'up',20);
    t.mock.timers.setTime(start+600001);
    TrafficWindow.count(m,'up',13);TrafficWindow.close(m);await f.flush();
    await f.fire(start+605000);await f.fire(start+1205000);
    assert.deepEqual(f.sent.map(v=>v.traffic),[{7:[20,0]},{7:[13,0]}]);
});

test('late data after an ACK gets its own batch; >500 users are split without loss',async t=>{
    const f=fixture(t);
    for(let uid=1;uid<=501;uid++) {
        const m=f.open(uid);
        TrafficWindow.count(m,'down',uid);
        TrafficWindow.close(m);
        await f.flush();
    }
    await f.fire(start+605000);
    await f.fire(start+606000);
    assert.deepEqual(f.sent.map(b=>Object.keys(b.traffic).length),[500,1]);
    const total = f.sent.flatMap(b=>Object.values(b.traffic)).reduce((n,v)=>n+v[1],0);
    assert.equal(total,501*502/2);
    const extra={...f.deposits[0],id:crypto.randomUUID(),down:12};
    await f.instance.fetch({json:async()=>extra});
    await f.fire(start+611000);
    assert.deepEqual(f.sent[2].traffic,{1:[0,12]});
    await f.instance.fetch({json:async()=>extra});
    await f.fire(start+630000);
    assert.equal(f.sent.length,3);
});

test('one node cannot submit into another node or use a misaligned period',async t=>{
    const f=fixture(t);
    const entry={uid:1,node:'17',up:1,down:0,id:crypto.randomUUID(),period:600,start:start/1000,end:start/1000+600};
    for(const invalid of [{node:'18'},{start:entry.start-1},{period:0},{uid:0},{down:-1}]) {
        const response=await f.instance.fetch({json:async()=>({...entry,...invalid})});
        assert.equal(response.status,400);
    }
    assert.equal(f.due,null);
});


test('actual sender rejects redirects, bad JSON and incorrect ACKs, then drains the original batch', async t => {
    const f=fixture(t);
    delete f.instance.send;
    const env=f.instance.env;
    env.XB_BASE='https://panel.invalid/'; env.XB_TOKEN='fake-fixture';
    const requests=[], warnings=[];
    t.mock.method(console, 'warn', (...args) => warnings.push(args.join(' ')));
    t.mock.method(globalThis,'fetch',async (url, options)=>{
        requests.push({url,options});
        if (requests.length===1) return new Response(null,{status:307, headers:{location:'https://other.invalid/'}});
        if (requests.length===2) return new Response('not JSON');
        if (requests.length===3) return Response.json({status:'success',data:{batch:'not-the-batch'}});
        if (requests.length===4) throw new TypeError('fixture-do-not-log-this');
        return Response.json({status:'success',data:{batch:JSON.parse(options.body).batch}});
    });
    const m=f.open(17); TrafficWindow.count(m,'up',42); TrafficWindow.close(m); await f.flush();
    for (const delta of [605,625,665,745,905]) await f.fire(start+delta*1000);
    assert.equal(requests.length,5);
    for(const {url,options} of requests) {
        assert.equal(url,'https://panel.invalid/api/v2/server/cf-traffic');
        assert.equal(options.method,'POST');
        assert.equal(options.redirect,'manual'); // Supported by the deployed 2025-11-04 runtime.
        assert.equal(options.body,requests[0].options.body);
    }
    const body=JSON.parse(requests[0].options.body);
    assert.equal(body.node_id,'17'); assert.equal(body.token,env.XB_TOKEN);
    assert.deepEqual(body.traffic,{'17':[42,0]});
    assert.match(body.batch,/^cfw1-\d{10}-600-[0-9a-f]{32}$/);
    assert.equal(warnings.length,4);
    assert.doesNotMatch(warnings.join(' '),/fixture|cfw1-/);
    await f.fire(start+1210000);
    assert.equal(requests.length,5);
    assert.equal(f.db.prepare('SELECT done FROM windows').get().done,1);
});

test('ambiguous deposit is journaled and Cron restores the same event without another charge', async t=>{
    const f=fixture(t), m=f.open(8), env=m.env, journal=new Map();
    const get=env.XB_METER.get;
    env.XB_METER.get=name=>({fetch:async(...args)=>{
        await get(name).fetch(...args);
        throw new Error('simulated lost deposit response');
    }});
    env.KV={
        put:async(k,v)=>journal.set(k,v), get:async k=>JSON.parse(journal.get(k)),
        list:async({prefix})=>({keys:[...journal.keys()].filter(k=>k.startsWith(prefix)).map(name=>({name}))}),
        delete:async k=>journal.delete(k),
    };
    t.mock.method(console,'warn',()=>{});
    TrafficWindow.count(m,'down',19); TrafficWindow.close(m);
    const settle=()=>new Promise(resolve=>setImmediate(resolve));
    await settle(); t.mock.timers.tick(250); await settle(); t.mock.timers.tick(500); await f.flush();
    assert.equal(journal.size,1); assert.equal(f.deposits.length,3);
    assert.equal(new Set(f.deposits.map(e=>e.id)).size,1);
    env.XB_METER.get=get;
    f.reopen();
    await worker.scheduled({},env,m.ctx); await f.flush();
    assert.equal(journal.size,0);
    await f.fire(start+605000);
    assert.deepEqual(f.sent.map(w=>w.traffic),[{8:[0,19]}]);
});
