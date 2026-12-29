# Quartermaster

Keeps the skills of your coding agents on your Kanboard, and keeps every computer in step with them. You edit or
upload a package once and release it. The people who have it say yes, and a small client installs it into Claude Code,
Codex, Antigravity, Cursor, Grok Build, Muse Code, OpenCode and Pi.

Nothing runs on anyone's computer by surprise. A version reaches nobody until a person releases it, and nobody gets it
until they say yes to those exact files. When a new version can run something the last one could not, even people whose
packages update by themselves are asked again.

## Install

Extract the Quartermaster folder into `plugins/Quartermaster` on Kanboard 1.2.47 or later with PHP 8.4 or later, and
open Kanboard once to create the tables (SQLite, MariaDB or PostgreSQL). Set **Application URL** in Settings →
Application settings, because computers and links use it. These are optional:

| Plugin | What it adds |
| --- | --- |
| Harbor 2.6 | The suite's look and an entry in the launcher |
| McpServer 0.8 | [MCP tools](#mcp-tools) for agents |
| Agents 0.13 | Tells agents from people, so what an agent saves waits for a person |
| Foreman 1.0 | Looks for new commits in your GitHub sources every hour |

## Connect a computer

It needs Node 20 or later and nothing else. Open **My computers**, choose **Connect a computer**, and run the two lines
it shows. The code works once, for ten minutes. The client puts itself in `~/.local/share/quartermaster` and adds the
command `quartermaster` to `~/.local/bin`. Then:

```sh
quartermaster sync        # bring this computer in step now
quartermaster timer on    # and every 15 minutes from now on (systemd or launchd)
```

| Command | What it does |
| --- | --- |
| `check` | Lists every skill of every agent on this computer, also those from elsewhere. Changes nothing |
| `status` | What is installed and what waits |
| `undo`, `resume` | Goes back to the version before, and forward again |
| `restore` | Puts back a copy you edited. Yours is kept in `~/.local/share/quartermaster/kept` |
| `propose` | Sends what you changed in a copy to Kanboard |
| `link 12 ~/src/app` | Says where project 12 lies here. Its skills go into that folder and nowhere else |
| `push ~/src/skills` | Sends the packages of a checkout, at its newest commit. Allow it for this computer first, under **My computers** |
| `takeover` | Lists what the old installer put in the way, and takes it over with `--apply` |
| `confirm on` | Every new version also waits for a word on this computer |
| `leave --clear` | Disconnects and removes what it installed. Copies you edited are kept in the same folder as with `restore` |

Beige Code has all of this as an add-on, without the command.

## What each agent gets

Every agent gets the skills. The rest of a package goes only where the agent has a place for it, and the computer's page
says what was left out.

| Agent | How it gets a package | Hooks and MCP servers | Tested with |
| --- | --- | --- | --- |
| Claude Code | As a plugin, through its own command, in every account folder | Yes | Its command |
| Codex | As flat skills, or as a plugin when the package has a Codex manifest | As a plugin, once you trust them in Codex | Its command |
| Antigravity | As a plugin, through its own command | Yes | Its command |
| Grok Build | Reads Claude Code's copy, or its own plugin | Only after you trust them yourself | Its command |
| Muse Code | Reads the flat skills, or its own plugin | Once you approve them there | Its command |
| Cursor | Flat skills | No | Files only |
| OpenCode | Flat skills | No | Files only |
| Pi | Flat skills | No | Files only |

"Files only" means that the files were compared by hash, and the agent itself was not asked. An agent usually needs a new
session before it sees a change.

A flat skill is named after its package, so `prune` in `orchard-notes` becomes `orchard-notes-prune`. If a skill with
that name is there already and is not from Quartermaster, it is left alone and reported.

## Who may do what

| | Read | Suggest | Save | Release | Say yes |
| --- | --- | --- | --- | --- | --- |
| Everyone with an account | The site's packages | Yes | | | For themselves |
| Member of a project | Its packages too | Yes | | | For themselves |
| Manager of a project | Its packages too | Yes | Its packages | Its packages | For themselves |
| Account with the role Manager | The site's packages | Yes | The site's packages | The site's packages | For themselves |
| Administrator | All | Yes | All | All | For themselves |
| Agent | What its account sees | Yes | As far as its account may | Never | Never |
| Computer | What its person accepted | On top of that | Packages from Git, when its person allowed it | Never | Never |

Something new that can run is accepted only on Kanboard's own page, never over the API. Can run means a program, a hook, a
server, a permission or a command that runs while a skill loads. When Quartermaster is not sure, it counts: a skill whose
header is written in an unusual way, a kind of file it does not know, or settings outside a folder such as `assets` or
`references`.

A command can pick the file it starts while it runs, and nobody sees that from outside. So once something in a package can
run, or a text in it gives a command, a change to any other file asks as well. Only what an agent reads stays words:
Markdown, files such as `LICENSE`, and the lines of a manifest that describe the package.

Those count too, every one of them, when something starts by itself in a way Quartermaster does not know. For a hook, a
server or a command that runs while a skill loads, it knows three:

- a file of the package: `"${CLAUDE_PLUGIN_ROOT}/hooks/check.sh" --quiet`
- a file of the package behind `sh`, `bash`, `zsh`, `dash`, `ksh`, `node`, `bun`, `python`, `python3`, `ruby`, `perl` or `php`
- a program that takes only the files it is told, such as `npx`, `uvx` or `git`

Plain words may follow on the same line. A variable, a star, a second command, another program or an entry it does not know
makes every file in the package count.

Two things stay up to you. A program you accepted may read the texts next to it, or download something, so read programs
before you say yes. And an agent follows a text in plain words too: new commands, addresses and folders in a text are
listed and ask again, but no list finds every way to say something.

What a computer sends back is a suggestion, also when its person may save. `push` is the one exception. It brings new
versions of packages that Git owns, for the packages its person manages, and they wait for a release like any other. A
computer may do that only after its person allowed it, one computer at a time.

Whoever may suggest can do so for free, so there is a limit: 3 MB in one suggestion, and 100 suggestions or 30 MB of them for
one account. Closed ones make room first.

A manager may let the words that agents save go out without a release by hand. Anything that can run still waits, and the
rule ends when that person no longer manages the project.

Everything else a person may do, they may also do over the API and MCP with their own token, and that includes releasing.
Quartermaster knows from the Agents plugin which accounts are agents. Without that plugin an agent's account counts as a
person, so install it, or give agents accounts that manage nothing.

The name of a package exists once on a Kanboard. Whoever tries one that is taken learns that, and nothing else about it.

A yes is for the exact files of a version. When a later version has the very same files, as after bringing an old one back,
the answer someone gave still counts, a no as well as a yes.

## How it stays safe

- **Files are known by their hash.** The client compares every file with what the version names and installs nothing from
  a package with a wrong one. If the package comes from Git and that commit is on the computer, it compares with Git too.
- **An install happens whole or not at all.** If the client is killed half way, the next run finishes or undoes it.
- **A copy you edited stays.** It is shown as `edited`, and as `conflict` when a newer version waits.
- **The list never goes backwards.** After Kanboard was restored from a backup, the client stops and says so.
- **Archives are read as data.** Links, paths out of the folder and very large archives are refused.
- **A question about news is one small request** of 32 bytes in the answer, so 15 minutes apart costs nothing.
- **When Kanboard is away**, everything installed keeps working and the client exits with 3.

## MCP tools

| Tool | For |
| --- | --- |
| `quartermaster_library` | Finding and reading packages, versions and differences |
| `quartermaster_edit` | Making packages and saving versions |
| `quartermaster_release` | What waits for a release, releasing, recalling, choosing agents |
| `quartermaster_people` | Who gets what |
| `quartermaster_mine` | Your own packages and computers |
| `quartermaster_proposals` | Suggestions |
| `quartermaster_sources` | Public GitHub repositories |
| `quartermaster_removal` | Deleting a package |

The JSON-RPC API has the same under names such as `getQuartermasterPackages`.

## Develop

```sh
node --test 'Test/client/*.test.mjs'                            # the client, on folders of its own
docker compose -f Test/e2e/docker-compose.yml up -d --wait      # a throwaway Kanboard on 127.0.0.1:18431
node Test/e2e/whole.mjs                                         # two people, an agent and three computers
MARKETPLACE=<copy of a marketplace> node Test/e2e/marketplace.mjs   # and takeover.mjs
PLAYWRIGHT=<folder of playwright> node Test/e2e/pages.mjs
node Test/e2e/overlay.mjs                                       # a home folder on an overlay; needs no Kanboard
docker compose -f Test/e2e/docker-compose.yml down -v
```

The client refuses to run its tests against your real home folder.
