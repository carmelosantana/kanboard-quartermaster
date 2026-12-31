// Finds Node again. Homebrew, nvm and others keep each version in a folder of its own and delete it with the next update,
// so the path Node runs from is not one to write down.
import {realpathSync} from 'node:fs';
import {join} from 'node:path';

const PLACES = ['/opt/homebrew/bin', '/usr/local/bin', '/usr/bin', '/home/linuxbrew/.linuxbrew/bin'];
const real = path => { try { return realpathSync(path); } catch { return ''; } };
const sh = text => `'${text.replaceAll("'", `'\\''`)}'`;

/** A path to this same Node that an update leaves in place, or the one it runs from. */
export function lasting({running = process.execPath, places = PLACES} = {}) {
  const here = real(running), brew = /^(.*)\/Cellar\/([^/]+)\/[^/]+\/(.+)$/.exec(here);
  const links = [...(brew ? [join(brew[1], 'opt', brew[2], brew[3])] : []), ...places.map(p => join(p, 'node'))];
  return links.find(link => link !== here && real(link) === here) ?? running;
}

/** A small shell script that runs main with the Node it knows, and looks for another one when that is gone. */
export function launcher({node, main, places = PLACES}) {
  const homes = ['.nvm/versions/node/*/bin', '.local/share/fnm/node-versions/*/installation/bin', '.local/share/mise/installs/node/*/bin', '.volta/bin'];
  return `#!/bin/sh
# Quartermaster client
main=${sh(main)}
[ -x ${sh(node)} ] && exec ${sh(node)} "$main" "$@"
for node in "$(command -v node)" ${[...places.map(p => sh(join(p, 'node'))), ...homes.map(p => `"$HOME"/${p}/node`)].join(' ')}; do
  [ -x "$node" ] && "$node" -e 'process.exit(parseInt(process.versions.node) < 20 ? 1 : 0)' 2>/dev/null && exec "$node" "$main" "$@"
done
echo 'Quartermaster needs Node 20 or newer, and finds none here any more.' >&2
exit 2
`;
}
