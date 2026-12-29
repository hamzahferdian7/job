'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { createJobStageUndo, retractOwnMessage } = require('../src/integrations/job-stage-undo');

// Caption: dua sesi dan dua chat sintetis membuktikan revoke tidak berganti identitas pengirim.
test('gateway menyimpan ID sebelum sukses, membatalkan antrean, dan menarik dengan sesi asli', async t => {
    const spoolPath = await fs.mkdtemp(path.join(os.tmpdir(), 'job-wa-test-'));
    t.after(() => fs.rm(spoolPath, { recursive: true, force: true }));
    const work = [];
    const seen = [];
    const gateway = createJobStageUndo({
        spoolPath,
        call: async data => {
            seen.push(data);
            if (data.action === 'pull') return work.splice(0);
            if (data.action === 'claim') return { state: data.token === 'blocked' ? 'blocked' : 'claimed' };
            if (data.action === 'sent') work.push({ token: data.token, session_id: data.session, wa_id: data.id });
            return {};
        },
        outboundClient: async session => ({ session }),
        retract: async (client, id) => {
            seen.push({ action: 'revoke_transport', session: client.session, id });
            return { state: 'revoked' };
        },
    });
    for (const [session, number] of [['main', '999-321@g.us'], ['sales1', '620001']]) {
        const messageId = 'true_' + number + '_WAFAKE';
        const response = await gateway.dispatch({ token: session, session, number,
            send: async claim => await claim() ? { id: { _serialized: messageId }, ack: 1 } : null,
        });
        assert.equal(response.code, 200);
        assert.equal(response.body.messageId, messageId);
        assert.ok(seen.some(event => event.action === 'sent' && event.id === messageId && event.session === session));
    }
    const cancelled = await gateway.dispatch({ token: 'blocked', session: 'main', number: '999-321@g.us',
        send: async claim => { assert.equal(await claim(), false); return null; },
    });
    assert.equal(cancelled.code, 409);
    await gateway.receipt('sales1', 'true_620001_WAFAKE');
    await gateway.tick();
    assert.deepEqual(seen.filter(event => event.action === 'revoke_transport').map(event => event.session), ['main', 'sales1']);
    assert.ok(seen.some(event => event.action === 'receipt' && event.session === 'sales1'));
});

test('penolakan revoke tidak mencoba hapus lokal', async () => {
    const id = 'true_999-123@g.us_WAFAKE';
    const client = { pupPage: { evaluate: async (callback, arg) => {
        global.window = { Store: {
            Msg: { get: () => ({ id: { fromMe: true, _serialized: id } }) },
            MsgActionChecks: { canSenderRevokeMsg: () => false },
            Cmd: { sendDeleteMsgs: () => assert.fail('Hapus lokal tidak boleh dipanggil') },
        } };
        try { return await callback(arg); } finally { delete global.window; }
    } } };
    assert.equal((await retractOwnMessage(client, id)).state, 'failed');
});

test('gateway BCM menarik lewat modul WA Web dan mempertahankan media', async () => {
    const id = 'true_999-123@g.us_WAFAKE';
    const message = { id: { fromMe: true, $1: id, remote: '999-123@g.us' }, type: 'image', t: 1760000000 };
    const chat = {};
    const modules = {
        WAWebCollections: { Msg: { get: () => message }, Chat: { get: () => chat } },
        WAWebMsgActionCapability: { canSenderRevokeMsg: () => true },
        WAWebCmd: { Cmd: { sendRevokeMsgs: (target, payload, options) => {
            assert.equal(target, chat);
            assert.deepEqual(payload, { list: [message], type: 'message' });
            assert.deepEqual(options, { clearMedia: false });
            message.type = 'revoked';
        } } },
    };
    const client = { pupPage: { evaluate: async (callback, arg) => {
        global.window = { require: name => modules[name], Debug: { VERSION: '2.3000.0' },
            WWebJS: { compareWwebVersions: () => true } };
        try { return await callback(arg); } finally { delete global.window; }
    } } };
    assert.deepEqual(await retractOwnMessage(client, id), { state: 'revoked', timestamp: message.t });
    assert.equal((await retractOwnMessage(client, 'true_999-123@g.us_OTHER')).state, 'failed');
});

test('arsip menandai pesan setelah WA mengonfirmasi penarikan dari Dashboard', async t => {
    const spoolPath = await fs.mkdtemp(path.join(os.tmpdir(), 'job-wa-retract-'));
    t.after(() => fs.rm(spoolPath, { recursive: true, force: true }));
    const item = { token: 'simulasi', session_id: 'main', wa_id: 'true_999-123@g.us_WAFAKE' };
    const archive = [];
    const results = [];
    const client = {};
    let state = 'retry';
    const gateway = createJobStageUndo({
        spoolPath, outboundClient: async () => client,
        call: async data => data.action === 'pull' ? [item] : results.push(data.state),
        retract: async () => ({ state, timestamp: 1760000000 }),
        onRetracted: async (...args) => archive.push(args),
    });
    await gateway.tick();
    assert.deepEqual(archive, []);
    state = 'revoked';
    await gateway.tick();
    assert.deepEqual(archive, [[item, { state, timestamp: 1760000000 }, client]]);
    assert.deepEqual(results, ['retry', 'revoked']);
});

test('hasil yang tidak pasti tersimpan dan tidak membuka fallback kirim ulang', async t => {
    const spoolPath = await fs.mkdtemp(path.join(os.tmpdir(), 'job-wa-offline-'));
    t.after(() => fs.rm(spoolPath, { recursive: true, force: true }));
    const events = [];
    let unavailable = true;
    const gateway = createJobStageUndo({
        spoolPath, outboundClient: async () => null,
        call: async data => {
            if (data.action === 'pull') return [];
            if (data.action === 'claim') return { state: 'claimed' };
            if (unavailable) throw new Error('DB simulasi offline');
            events.push(data.action);
            return {};
        },
    });
    const outcome = await gateway.dispatch({
        token: 'simulasi', session: 'main', number: '620001',
        send: async claim => {
            assert.equal(await claim(), true);
            return { id: { _serialized: 'true_620001@c.us_PERSIST' }, ack: 1 };
        },
    });
    assert.equal(outcome.code, 409);
    assert.equal(outcome.body.state, 'uncertain');
    assert.equal((await fs.readdir(spoolPath)).length, 2);
    unavailable = false;
    await gateway.tick();
    assert.deepEqual(events.sort(), ['sent', 'uncertain']);
    assert.equal((await fs.readdir(spoolPath)).length, 0);
});
