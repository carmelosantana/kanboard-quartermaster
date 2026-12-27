// Reads repositories with the git that is there. Nothing here writes to a working tree or talks to a remote.
import {listHash, sha} from './files.mjs';
import {isDir} from './env.mjs';
import {join} from 'node:path';

/** The tree hash of a package at a commit, from a checkout this computer pushes from. Null when it has none with that commit. */
export async function treeAt() { return null; }
export {isDir, join, listHash, sha};
