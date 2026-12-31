// Runs the client every few minutes on a computer without Beige Code: a systemd user timer, or launchd on a Mac.
import {existsSync} from 'node:fs';
import {fileURLToPath} from 'node:url';
import {join} from 'node:path';
import {remove, writeFile} from './files.mjs';
import {lasting, launcher} from './node.mjs';

const NAME = 'quartermaster', LABEL = 'factory.beige.quartermaster';
const script = fileURLToPath(new URL('../quartermaster.mjs', import.meta.url));
const quote = s => `"${s.replace(/["\\$%]/g, c => (c === '%' ? '%%' : '\\' + c))}"`;
const xml = s => s.replace(/[&<>]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;'}[c]));

export async function timer(env, what, {minutes = 15} = {}) {
  if (!['on', 'off', 'status'].includes(what)) throw new Error('Use it like this: quartermaster timer on|off|status');
  const mac = env.platform === 'darwin';
  if (!mac && env.platform !== 'linux') throw new Error('There is no timer for this system yet. Run "quartermaster run" from its own scheduler.');
  // The scheduler runs a small script that finds Node again, because an update of Node can move it.
  const start = join(env.data, 'timer.sh');
  const files = [...(mac ? [join(env.home, 'Library', 'LaunchAgents', LABEL + '.plist')] : ['service', 'timer'].map(e => join(env.env.XDG_CONFIG_HOME || join(env.home, '.config'), 'systemd', 'user', `${NAME}.${e}`))), start];
  // A test writes the files into its own HOME and leaves the system's scheduler alone.
  const tell = async (...args) => env.testing ? {ok: true, out: '', err: ''} : env.run(mac ? '/bin/launchctl' : 'systemctl', args, {extra: Object.fromEntries(['XDG_RUNTIME_DIR', 'DBUS_SESSION_BUS_ADDRESS'].filter(k => env.env[k]).map(k => [k, env.env[k]]))});
  const uid = process.getuid?.() ?? 0;
  if (what === 'status') return {on: files.every(existsSync), files};
  if (what === 'off') {
    await (mac ? tell('bootout', `gui/${uid}/${LABEL}`) : tell('--user', 'disable', '--now', `${NAME}.timer`));
    files.forEach(remove);
    if (!mac) await tell('--user', 'daemon-reload');
    return {on: false, files};
  }
  const every = Math.max(1, Math.round(minutes));
  writeFile(start, launcher({node: lasting(), main: script}), 0o755);
  if (mac) writeFile(files[0], `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>Label</key><string>${LABEL}</string>
  <key>ProgramArguments</key><array>${['/bin/sh', start, 'sync', '--quiet'].map(a => `<string>${xml(a)}</string>`).join('')}</array>
  <key>StartInterval</key><integer>${every * 60}</integer>
  <key>RunAtLoad</key><true/>
  <key>ProcessType</key><string>Background</string>
</dict></plist>
`, 0o644); else {
    writeFile(files[0], `[Unit]
Description=Keep agent skills in step with Kanboard
After=network-online.target

[Service]
Type=oneshot
ExecStart="/bin/sh" ${quote(start)} sync --quiet
# 1 means that something needs a look, 3 that Kanboard is away. Neither is a broken service.
SuccessExitStatus=1 3
Nice=10
`, 0o644);
    writeFile(files[1], `[Unit]
Description=Keep agent skills in step with Kanboard

[Timer]
OnStartupSec=2min
OnUnitActiveSec=${every}min
RandomizedDelaySec=1min

[Install]
WantedBy=timers.target
`, 0o644);
  }
  if (!mac) await tell('--user', 'daemon-reload');
  const r = await (mac ? tell('bootstrap', `gui/${uid}`, files[0]) : tell('--user', 'enable', '--now', `${NAME}.timer`));
  if (!r.ok) throw new Error(`The timer is written but not started: ${r.err}`);
  return {on: true, files, minutes: every};
}
