'use strict';

const { spawn } = require('node:child_process');
const { createHash } = require('node:crypto');
const fs = require('node:fs/promises');
const path = require('node:path');

/** Caption: bridge lokal menghindari endpoint publik yang bisa memalsukan undo Nota. */
function callJobBridge(bridgePath, data) {
    return new Promise((resolve, reject) => {
        const child = spawn('/usr/bin/php', [bridgePath], { stdio: ['pipe', 'pipe', 'ignore'] });
        let output = '';
        const timeout = setTimeout(() => child.kill(), 8000);
        child.on('error', reject);
        child.stdin.on('error', reject);
        child.stdout.on('data', bytes => { output += bytes; });
        child.on('close', code => {
            clearTimeout(timeout);
            if (code !== 0) return reject(new Error('Bridge undo WA tidak siap.'));
            try { resolve(JSON.parse(output)); } catch (error) { reject(error); }
        });
        child.stdin.end(JSON.stringify(data));
    });
}

/** Caption: library dapat beralih ke hapus lokal; gunakan jalur revoke saja dengan pemeriksaan pengirim. */
async function retractOwnMessage(client, messageId) {
    return client.pupPage.evaluate(async id => {
        const { Msg, Chat } = window.Store ?? window.require('WAWebCollections');
        const message = Msg.get(id) || (await Msg.getMessagesById([id]))?.messages?.[0];
        if (!message) return { state: 'retry', reason: 'Pesan belum ditemukan pada sesi pengirim' };
        if (!message.id?.fromMe || (message.id._serialized ?? message.id.$1) !== id) {
            return { state: 'failed', reason: 'ID pesan tidak cocok dengan sesi pengirim' };
        }
        if (message.type === 'revoked') return { state: 'revoked', timestamp: message.t };
        const checks = window.Store?.MsgActionChecks ?? window.require('WAWebMsgActionCapability');
        if (!checks.canSenderRevokeMsg(message)) {
            return { state: 'failed', reason: 'WhatsApp menolak Hapus untuk semua orang' };
        }
        const chat = Chat.get(message.id.remote) || await Chat.find(message.id.remote);
        if (!chat) return { state: 'retry', reason: 'Chat belum tersedia pada sesi pengirim' };
        const cmd = window.Store?.Cmd ?? window.require('WAWebCmd').Cmd;
        const compare = window.WWebJS?.compareWwebVersions ?? window.compareWwebVersions;
        if (compare(window.Debug.VERSION, '>=', '2.3000.0')) {
            await cmd.sendRevokeMsgs(chat, { list: [message], type: 'message' }, { clearMedia: false });
        } else {
            await cmd.sendRevokeMsgs(chat, [message], { clearMedia: false, type: 'Sender' });
        }
        return (Msg.get(id) ?? message).type === 'revoked'
            ? { state: 'revoked', timestamp: message.t }
            : { state: 'retry', reason: 'Menunggu konfirmasi tarik dari WhatsApp' };
    }, messageId);
}

function createJobStageUndo({
    bridgePath, spoolPath, outboundClient, onRetracted,
    call = data => callJobBridge(bridgePath, data), retract = retractOwnMessage,
}) {
    let busy = false;
    let disabled = false;

    /** Caption: kiriman sukses dan revoke HP harus selamat saat MySQL atau proses PHP terputus. */
    async function record(data) {
        await fs.mkdir(spoolPath, { recursive: true, mode: 0o700 });
        const body = JSON.stringify(data);
        const name = path.join(spoolPath, createHash('sha256').update(body).digest('hex') + '.json');
        const temporary = name + '.' + process.pid + '.' + Math.random().toString(16).slice(2) + '.tmp';
        await fs.writeFile(temporary, body, { mode: 0o600 });
        await fs.rename(temporary, name);
        const result = await call(data);
        if (!result.disabled) await fs.rm(name, { force: true });
        else disabled = true;
        return result;
    }

    async function dispatch({ token, session, number, send }) {
        let acquired = false;
        let previous;
        try {
            const message = await send(async () => {
                previous = await call({ action: 'claim', token, session, number });
                if (previous.state === 'claimed') {
                    acquired = true;
                    return true;
                }
                return false;
            });
            if (!acquired) {
                if (previous?.state === 'sent') {
                    return { code: 200, body: { status: 'success', usedSession: previous.session, messageId: previous.messageId, ack: previous.ack } };
                }
                return { code: previous?.disabled ? 503 : 409,
                    body: { state: previous?.state ?? 'disabled', error: 'Paket WA dibatalkan atau hasil sebelumnya perlu diperiksa' } };
            }
            const id = message?.id?._serialized;
            if (!id?.startsWith('true_')) throw new Error('ID WA tidak tersedia.');
            const persisted = await record({ action: 'sent', token, session, id, ack: message.ack });
            if (persisted.disabled) throw new Error('Bridge undo WA dinonaktifkan.');
            return { code: 200, body: { status: 'success', usedSession: session, messageId: id, ack: message.ack } };
        } catch (error) {
            if (acquired) {
                await record({ action: 'uncertain', token, session }).catch(() => {});
                return { code: 409, body: { state: 'uncertain', error: 'Hasil kirim WA perlu diperiksa sebelum mencoba ulang' } };
            }
            return { code: 503, body: { state: 'not_ready', error: 'Sesi WA belum siap mengirim paket Nota' } };
        }
    }

    async function tick() {
        if (busy) return;
        busy = true;
        try {
            const work = await call({ action: 'pull' });
            disabled = Boolean(work.disabled);
            if (disabled) return;
            const names = await fs.readdir(spoolPath).catch(error => {
                if (error.code === 'ENOENT') return [];
                throw error;
            });
            for (const name of names.filter(name => /^[a-f0-9]{64}\.json$/.test(name)).slice(0, 30)) {
                const file = path.join(spoolPath, name);
                try {
                    const result = await call(JSON.parse(await fs.readFile(file, 'utf8')));
                    if (result.disabled) {
                        disabled = true;
                        return;
                    }
                    await fs.rm(file, { force: true });
                } catch (error) {
                    if (error.code !== 'ENOENT') throw error;
                }
            }
            for (const item of work) {
                let result;
                try {
                    const client = await outboundClient(item.session_id);
                    result = client ? await retract(client, item.wa_id) : { state: 'retry', reason: 'Sesi pengirim WA sedang offline' };
                    if (result.state === 'revoked') await onRetracted?.(item, result, client);
                } catch {
                    result = { state: 'retry', reason: 'WhatsApp belum mengonfirmasi penarikan' };
                }
                await call({ action: 'retract_result', token: item.token, state: result.state, reason: result.reason });
            }
        } finally {
            busy = false;
        }
    }

    return {
        dispatch, tick,
        receipt: (session, id) => disabled ? Promise.resolve() : record({ action: 'receipt', session, id }),
        ack: (session, id, ack) => disabled ? Promise.resolve() : call({ action: 'ack', session, id, ack }),
    };
}

module.exports = { createJobStageUndo, retractOwnMessage };
