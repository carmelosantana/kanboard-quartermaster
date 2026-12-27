// The installer this client can take over from: "./install" of the carmelosantana marketplace. It is only looked at here.
import {existsSync, readdirSync} from 'node:fs';
import {join} from 'node:path';

export const OLD_MARKET = 'carmelosantana';

export function oldInstaller(env) {
  const units = join(env.env.XDG_CONFIG_HOME || join(env.home, '.config'), 'systemd', 'user');
  let agents = [];
  try { agents = readdirSync(join(env.home, 'Library', 'LaunchAgents')).filter(n => /skills-sync/.test(n)); } catch { /* not a Mac */ }
  return {timer: existsSync(join(units, 'timers.target.wants', 'skills-sync.timer')) || agents.length > 0};
}
