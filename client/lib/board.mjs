// Talks to Kanboard. Every answer is JSON up to a limit, and every failure is one of two kinds.
import {plain} from './trust.mjs';

/** Kanboard could not be reached or could not answer. What is installed stays as it is. */
export class Away extends Error {}
/** Kanboard answered no. */
export class Refused extends Error {
  constructor(message, status, code = '') { super(message); this.status = status; this.code = code; }
}

/** The most bytes of an answer, unpacked. A set names up to 500 packages with their files, and "files" brings up to 6 MB as base64. */
const ANSWER = {set: 64_000_000, files: 12_000_000, propose: 32_000_000}, SMALL = 1_000_000;
class TooMuch extends Error {}
async function read(answer, most) {
  const parts = [];
  let size = 0;
  for await (const part of answer.body ?? []) {
    if ((size += part.length) > most) throw new TooMuch();
    parts.push(part);
  }
  return Buffer.concat(parts).toString('utf8');
}

export class Board {
  constructor({url, token = '', timeout = 30000}) {
    this.url = address(url);
    this.token = token;
    this.timeout = timeout;
    this.traffic = [];
  }

  async ask(what, {query = {}, body} = {}) {
    const url = new URL(this.url);
    url.search = new URLSearchParams({quartermaster: what, ...query}).toString();
    const started = performance.now();
    const sent = body === undefined ? undefined : JSON.stringify(body);
    let answer, text;
    try {
      answer = await fetch(url, {method: sent === undefined ? 'GET' : 'POST', body: sent, redirect: 'manual', signal: AbortSignal.timeout(this.timeout),
        // One connection for each question. Installing can take longer than a server keeps a quiet one, and the report after it got lost.
        headers: {'X-Quartermaster-Token': this.token, Accept: 'application/json', Connection: 'close', ...(sent === undefined ? {} : {'Content-Type': 'application/json'})}});
      text = await read(answer, ANSWER[what] ?? SMALL);
    } catch (e) {
      if (e instanceof TooMuch) throw new Away(`${url.host} sent more than this computer takes in one answer.`);
      throw new Away(`${url.host} does not answer (${e.name === 'TimeoutError' ? 'no answer in time' : e.cause?.code ?? e.message}).`);
    }
    this.traffic.push({what, status: answer.status, sent: sent?.length ?? 0, got: text.length, ms: Math.round(performance.now() - started)});
    let json = null;
    try { json = JSON.parse(text); } catch { /* not from Quartermaster */ }
    if (answer.ok && json !== null && typeof json === 'object') return json;
    if (answer.status >= 400 && answer.status < 500 && answer.status !== 408 && answer.status !== 429 && typeof json?.error === 'string') throw new Refused(plain(json.error), answer.status, plain(json.code, 20));
    if (answer.status >= 300 && answer.status < 400) {
      // A Kanboard without the plugin sends everyone to its sign-in page.
      const {host = url.host} = URL.canParse(answer.headers.get('location') ?? '', url) ? new URL(answer.headers.get('location'), url) : {};
      throw new Away(host === url.host ? `${url.host} has no Quartermaster plugin at this address.` : `${url.host} sends this computer on to ${host}. Check the address.`);
    }
    throw new Away(plain(json?.error) || `${url.host} answered, but not as a Kanboard with Quartermaster (status ${answer.status}).`);
  }
}

/** Plain HTTP would show the token to the network. It is only for a board on this computer. */
export function address(url) {
  let u;
  try { u = new URL(url); } catch { throw new Error('This is not an address: ' + url); }
  if (u.protocol !== 'https:' && !(u.protocol === 'http:' && ['localhost', '127.0.0.1', '[::1]'].includes(u.hostname))) throw new Error('Use an https:// address. Plain http is only for a Kanboard on this computer.');
  if (u.username || u.password) throw new Error('Leave the name and password out of the address.');
  u.search = '';
  u.hash = '';
  return u.toString();
}
