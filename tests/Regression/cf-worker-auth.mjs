// Node 24. Load a fresh Worker isolate for each test, with no network or live credentials.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
const source = readFileSync(new URL('../../plugins/CfNodeManager/resources/worker/edgetunnel.worker.js', import.meta.url), 'utf8');
const user = { id: 7, uuid: '11111111-2222-4333-8444-555555555555' };
const users = (list = [user], tag = 'A') => Response.json({ users: list }, {headers: {etag: tag}});
const code = status => new Response(null, {status});
function fixture(t) {
    t.mock.timers.enable({apis:['Date','setTimeout'], now: 1704067200000});
    const queue = [], calls = [], jobs = [];
    const env = { XB_NODE_ID: '9', XB_BASE: 'https://panel.invalid/', XB_TOKEN: 'fixture', XB_AUTH_TTL:'60', XB_AUTH_STALE_MAX:'180' };
    const ctx = {waitUntil(p) { jobs.push(p); }};
    const api = runInNewContext(source.replace('export class TrafficWindow', 'class TrafficWindow')
        .replace('export default {', 'const worker = {') + '\n({load:Xboard授权加载, report:Xboard状态上报, parse:解析魏烈思请求, state:()=>Xboard授权缓存})', {
        Date, setTimeout, clearTimeout, Response, Map, ArrayBuffer, Uint8Array, TextEncoder, TextDecoder,
        AbortSignal: { timeout(ms) {
            const ctl = new AbortController();
            setTimeout(() => ctl.abort(), ms);
            return ctl.signal;
        }},
        fetch(url, opts) {
            calls.push({url, ...opts});
            const r = queue.shift();
            return typeof r === 'function' ? r(opts) : r;
        },
    });
    return {...api, queue, calls, jobs, env, ctx, get: (overrides = {}) => api.load({...env, ...overrides}, ctx),
        tick: ms => t.mock.timers.tick(ms), flush: async () => { while (jobs.length) await Promise.all(jobs.splice(0)); }};
}

test('an abandoned first request does not own the next connection, and its late reply cannot restore revoked access', async t => {
    const f=fixture(t), lost=Promise.withResolvers();
    f.queue.push(lost.promise,users([], 'B'));
    const first=f.get();
    f.tick(8001);
    assert.equal((await f.get()).size,0);
    assert.equal(f.calls.length,2);
    lost.resolve(users());
    assert.equal((await first).size,0);
    assert.equal((await f.get()).size,0);
    assert.ok(!Object.hasOwn(f.state(),'loading'));
});

test('cold peers read a completed snapshot with their own timers; no extra fetch in a burst',async t=>{
    const f=fixture(t), first=Promise.withResolvers();
    f.queue.push(first.promise);
    const leader=f.get(), others=Array.from({length:12},()=>f.get());
    assert.equal(f.calls.length,1);
    first.resolve(users());
    const map=await leader;
    f.tick(201);
    for (const m of await Promise.all(others)) assert.equal(m,map);
    assert.equal(f.calls.length,1);
    assert.equal(f.calls[0].redirect,'manual');
    assert.ok(f.calls[0].signal instanceof AbortSignal);
    assert.equal(map.get(user.uuid),7);
});

test('fresh, early revalidation, 304 without an ETag and revocation with an empty table',async t=>{
    const f=fixture(t);
    f.queue.push(users(),code(304),users([], 'B'));
    const map=await f.get();
    f.tick(49000);assert.equal(await f.get(),map);assert.equal(f.calls.length,1);
    f.tick(1000);assert.equal(await f.get(),map);await f.flush();
    assert.equal(f.calls[1].headers['If-None-Match'],'A');
    assert.equal(f.state().snapshot.validUntil,Date.now()+180000);
    f.tick(51000);await f.get();await f.flush();
    const revoked=await f.get();assert.equal(revoked.size,0);
    const frame=Uint8Array.from([0,...Buffer.from(user.uuid.replaceAll('-',''),'hex'),0,1,1,187,1,192,0,2,1]);
    assert.equal(f.parse(frame,'',map).匹配UUID,user.uuid);
    assert.equal(f.parse(frame,'',revoked).hasError,true);
});

test('only one background fetch; transient failures never extend the 180 second deadline',async t=>{
    const f=fixture(t), pending=Promise.withResolvers();
    f.queue.push(users(),pending.promise,code(502),code(502));
    const map=await f.get();f.tick(60000);
    for(let i=0;i<20;i++) assert.equal(await f.get(),map);
    assert.equal(f.calls.length,2);
    pending.resolve(code(502));await f.flush();
    f.tick(117000);assert.equal(await f.get(),map);await f.flush();
    f.tick(3000);assert.equal(await f.get(),null);
});

test('denied server token clears warm grants, rather than treating denial as outage',async t=>{
    const f=fixture(t);
    for(const status of [401,403,404,422]) {
        f.queue.push(users(),code(status));
        await f.get();f.tick(60000);await f.get();await f.flush();
        assert.equal(f.state().snapshot,null);f.tick(2100);
    }
});

test('redirects, orphan 304, errors, malformed and truncated lists cannot bootstrap a connection',async t=>{
    const f=fixture(t);
    for(const bad of [code(302),code(304),code(503),new Response('{'),Response.json({users:{}}),users([{}])]) {
        f.queue.push(bad);assert.equal(await f.get(),null);f.tick(2100);
    }
    assert.equal(await f.get({XB_TOKEN:''}),null);
    assert.equal(f.calls.length,6);
});

test('timeout covers the response body and permits subsequent recovery',async t=>{
    const f=fixture(t);let reading;
    f.queue.push(({signal})=>({status:200,headers:new Headers(),json:()=>new Promise((_,reject)=>{
        reading=true;signal.addEventListener('abort',()=>reject(new Error('body timeout')));
    })}),users());
    const pending=f.get();await new Promise(setImmediate);
    assert.equal(reading,true);f.tick(10000);assert.equal(await pending,null);
    f.tick(15000);await f.flush();assert.ok(f.calls[0].signal.aborted);
    f.tick(2100);assert.equal((await f.get()).size,1);
});

test('an old 304 cannot revalidate a new list and mismatched etags are ignored',async t=>{
    const f=fixture(t), old=Promise.withResolvers();
    f.queue.push(users(),old.promise,users([], 'B'),new Response(null,{status:304,headers:{etag:'A'}}));
    await f.get();f.tick(180000);const slow=f.get();f.tick(8100);await f.get();
    await new Promise(setImmediate);
    const before=f.state().snapshot;
    assert.equal(before.etag,'B');f.tick(3000);old.resolve(code(304));await slow;await f.flush();
    assert.equal(f.state().snapshot,before);f.tick(50000);await f.get();await f.flush();
    assert.equal(f.state().snapshot,before);
});

test('node, origin and rotated token never inherit a different snapshot or ETag',async t=>{
    const f=fixture(t);
    for(const config of [{},{XB_NODE_ID:'10'},{XB_NODE_ID:'10',XB_TOKEN:'changed'},{XB_BASE:'https://elsewhere.invalid'}]) {
        f.queue.push(users());await f.get(config);
    }
    assert.equal(f.calls.length,4);
    for (const c of f.calls) assert.equal(c.headers['If-None-Match'],undefined);
});

test('status reports are single-flight, coalesce to the newest snapshot, and retain the 120s heartbeat',async t=>{
    const f=fixture(t), pending=Promise.withResolvers();
    const a=new Map([['1',{ips:['192.0.2.1'],conns:1}]]);
    const b=new Map([['2',{ips:['192.0.2.2'],conns:1}]]);
    const c=new Map([['3',{ips:['192.0.2.3'],conns:2}]]);
    f.queue.push(pending.promise,Response.json({success:true}),Response.json({success:true}));
    f.report(f.env,f.ctx,a,false);f.report(f.env,f.ctx,a,false);f.report(f.env,f.ctx,b,false);f.report(f.env,f.ctx,c,false);
    assert.equal(f.calls.length,1);
    assert.equal(JSON.parse(f.calls[0].body).alive['1'][0],'192.0.2.1');
    pending.resolve(Response.json({success:true}));
    await new Promise(setImmediate);
    f.tick(5000);
    await new Promise(setImmediate);
    assert.equal(f.calls.length,2);
    const latest=JSON.parse(f.calls[1].body);
    assert.deepEqual(Object.keys(latest.alive),['3']);
    assert.equal(latest.online['3'],2);
    await f.flush();
    f.tick(119999);
    f.report(f.env,f.ctx,c,false);
    assert.equal(f.calls.length,2);
    f.tick(1);
    f.report(f.env,f.ctx,c,false);
    assert.equal(f.calls.length,3);
    await f.flush();
});

test('failed status reports keep only the latest snapshot and retry with backoff',async t=>{
    const f=fixture(t);
    const a=new Map([['1',{ips:['192.0.2.1'],conns:1}]]);
    const b=new Map([['2',{ips:['192.0.2.2'],conns:1}]]);
    f.queue.push(code(502),Response.json({success:true}));
    f.report(f.env,f.ctx,a,false);
    assert.equal(f.calls.length,1);
    await f.jobs[0];
    f.report(f.env,f.ctx,b,false);
    assert.equal(f.calls.length,1);
    f.tick(4999);assert.equal(f.calls.length,1);
    f.tick(1);await new Promise(setImmediate);
    assert.equal(f.calls.length,2);
    assert.deepEqual(Object.keys(JSON.parse(f.calls[1].body).alive),['2']);
    await f.flush();
});

test('the 10s handshake budget is independent of a slow but valid 15s background response',async t=>{
    const f=fixture(t), waiting=Promise.withResolvers();
    f.queue.push(waiting.promise);
    const cold=f.get();f.tick(10000);assert.equal(await cold,null);
    assert.equal(f.calls[0].signal.aborted,false);
    f.tick(5000);waiting.resolve(users());await f.flush();
    assert.equal((await f.get()).get(user.uuid),7);assert.equal(f.calls.length,1);
});
