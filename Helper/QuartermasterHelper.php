<?php

namespace Kanboard\Plugin\Quartermaster\Helper;

use Kanboard\Core\Base;
use Kanboard\Plugin\Quartermaster\Model\Devices;
use Kanboard\Plugin\Quartermaster\Model\Quartermaster;
use Kanboard\Plugin\Quartermaster\Model\Risks;

/** The small pieces the pages are made of. Everything a skill says goes through e(): it is never markup. */
final class QuartermasterHelper extends Base
{
    /** The states, in the words of the API, and their tone. A state is always a word. Colour only helps. */
    private const TONES = [
        'current' => 'success', 'behind' => 'warning', 'waiting' => '', 'edited' => 'warning', 'conflict' => 'error', 'declined' => '', 'unsupported' => '', 'failed' => 'error', 'unseen' => '',
        'released' => 'success', 'saved' => 'warning', 'recalled' => 'error', 'open' => 'info', 'accepted' => 'success', 'merged' => 'success', 'withdrew' => '', 'new' => 'info', 'changed' => 'warning', 'same' => 'success', 'refused' => 'error',
    ];
    private const AGENTS = ['claude' => 'Claude Code', 'codex' => 'Codex', 'antigravity' => 'Antigravity', 'cursor' => 'Cursor', 'grok' => 'Grok Build', 'muse' => 'Muse Code', 'opencode' => 'OpenCode', 'pi' => 'Pi'];
    /** Bytes of comparison on one page. The rest is a click away. */
    private const PATCHES_MAX = 160_000;

    /** Like Kanboard's own: text from t() is escaped already and is not escaped twice. */
    public function e(mixed $text): string
    {
        return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
    }

    /** Text of a file, exactly: here an &amp;amp; is what someone typed. */
    public function raw(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A drawing beside words, from the font Kanboard brings. It says nothing to a screen reader. */
    public function icon(string $name): string
    {
        return '<i class="fa fa-'.$name.' fa-fw" aria-hidden="true"></i>';
    }

    /** $label is markup: a text goes through raw() first. */
    public function pill(string $label, string $tone = '', string $state = ''): string
    {
        return '<span data-slot="pill"'.($tone === '' ? '' : ' data-tone="'.$tone.'"').($state === '' ? '' : ' data-state="'.$this->e($state).'"').'>'.$label.'</span>';
    }

    public function state(string $state, string $word = ''): string
    {
        return $this->pill($word !== '' ? $word : $this->word($state), self::TONES[$state] ?? '', $state);
    }

    /** Who owns a package. */
    public function owner(string $owner): string
    {
        return '<span class="qm-source">'.$this->icon($owner === 'git' ? 'code-fork' : 'columns').' '.($owner === 'git' ? t('Git') : t('Board')).'</span>';
    }

    /** "Released v3", or what stands above it. */
    public function latest(array $p): string
    {
        return match (true) {
            $p['head'] === 0 => $this->pill(t('Empty')),
            $p['head'] > $p['released'] => $this->pill(t('Draft v%d', $p['head']), 'warning', 'saved'),
            default => $this->pill(t('Released v%d', $p['released']), 'success', 'released'),
        };
    }

    /** "1 file" or "3 files": the words are given untranslated. */
    public function count(int $n, string $one, string $many): string
    {
        return $n === 1 ? t($one) : t($many, $n);
    }

    public function word(string $state): string
    {
        return match ($state) {
            'current' => t('current'), 'behind' => t('behind'), 'waiting' => t('waiting'), 'edited' => t('edited'), 'conflict' => t('conflict'), 'declined' => t('declined'), 'unsupported' => t('unsupported'), 'failed' => t('failed'), 'unseen' => t('unseen'),
            'released' => t('released'), 'saved' => t('draft'), 'recalled' => t('taken back'), 'open' => t('open'), 'accepted' => t('accepted'), 'merged' => t('arrived'), 'withdrew' => t('withdrawn'), 'new' => t('new'), 'changed' => t('changed'), 'same' => t('no change'), 'refused' => t('not usable'),
            default => $this->e($state),
        };
    }

    /** What a state means for the person who reads it. */
    public function means(string $state): string
    {
        return match ($state) {
            'behind' => t('The next sync brings it.'), 'waiting' => t('A newer version needs your answer.'), 'edited' => t('This copy has local changes.'), 'conflict' => t('Both the local copy and the release changed.'), 'declined' => t('You declined the newest version.'),
            'unsupported' => t('This agent cannot take all of it.'), 'failed' => t('The last try did not work.'), 'unseen' => t('This computer has been quiet too long to say.'), default => t('No action needed.'),
        };
    }

    /** What to do about it. */
    public function next(string $state): string
    {
        return match ($state) {
            'conflict' => t('Check both copies'), 'edited' => t('Review local edits'), 'failed' => t('See what went wrong'), 'unseen' => t('Start it to refresh this list'), 'behind' => t('Waiting for the next sync'),
            'unsupported' => t('Check agent support'), 'waiting' => t('Review what waits'), 'declined' => t('See previous answers'), default => t('No action needed'),
        };
    }

    /** How many versions wait for this person's yes. */
    public function waits(int $user): int
    {
        return $this->container['quartermaster']->people->waits($user);
    }

    public function agent(string $agent): string
    {
        return self::AGENTS[$agent] ?? $this->e($agent);
    }

    /** @return array<string, string> */
    public function agents(): array
    {
        return array_intersect_key(self::AGENTS, array_flip(Quartermaster::AGENTS));
    }

    public function time(int $at): string
    {
        if ($at === 0) {
            return t('never');
        }
        $seconds = max(0, $this->container['quartermaster']->now() - $at);
        $minutes = intdiv($seconds, 60);
        $full = $this->helper->dt->datetime($at);
        $text = match (true) {
            $seconds < 60 => t('just now'), $minutes < 60 => t('%d min ago', $minutes),
            $minutes < 1440 => t('%d h ago', intdiv($minutes, 60)),
            $minutes < 1440 * 31 => intdiv($minutes, 1440) === 1 ? t('1 day ago') : t('%d days ago', intdiv($minutes, 1440)),
            default => $this->e($full),
        };
        return '<time datetime="'.gmdate('Y-m-d\TH:i:s\Z', $at).'" title="'.$this->e($full).'">'.$text.'</time>';
    }

    public function bytes(int $bytes): string
    {
        return $bytes < 1000 ? ($bytes === 1 ? t('1 byte') : t('%d bytes', $bytes)) : ($bytes < 1_000_000 ? round($bytes / 1000, 1).' KB' : round($bytes / 1_000_000, 1).' MB');
    }

    public function link(string $label, string $action, array $params = [], string $class = ''): string
    {
        return '<a href="'.$this->href($action, $params).'"'.($class === '' ? '' : ' class="'.$class.'"').'>'.$label.'</a>';
    }

    public function href(string $action, array $params = []): string
    {
        return $this->helper->url->href('QuartermasterController', $action, ['plugin' => 'Quartermaster'] + $params);
    }

    /** Opens a form that changes something. Hidden values are escaped here. */
    public function form(string $action, array $hidden = [], string $attributes = ''): string
    {
        $html = '<form method="post" action="'.$this->helper->url->href('QuartermasterSaveController', $action, ['plugin' => 'Quartermaster']).'"'.($attributes === '' ? '' : ' '.$attributes).'>'.$this->helper->form->csrf();
        foreach ($hidden as $name => $value) {
            $html .= '<input type="hidden" name="'.$this->e($name).'" value="'.$this->raw((string) $value).'">';
        }
        return $html;
    }

    /** One button that is a form of its own. */
    public function button(string $label, string $action, array $hidden, string $class = 'btn', string $title = ''): string
    {
        return $this->form($action, $hidden, 'class="qm-inline"').'<button type="submit" class="'.$class.'"'.($title === '' ? '' : ' aria-label="'.$this->e($title).'"').'>'.$label.'</button></form>';
    }

    /**
     * Opens a dialog of the page itself. A link to #$id shows it, with the script as a real dialog and without it by :target.
     * $title is markup.
     */
    public function dialog(string $id, string $title): string
    {
        return '<dialog class="qm-dialog" id="'.$id.'" aria-labelledby="'.$id.'-title"><div class="qm-row"><h3 id="'.$id.'-title">'.$title.'</h3>'.$this->close($this->icon('times'), 'btn qm-text', t('Close')).'</div>';
    }

    /** Closes the dialog it is in. */
    public function close(string $label, string $class = 'btn', string $title = ''): string
    {
        return '<a href="#qm-top" class="'.$class.'" data-qm-close role="button"'.($title === '' ? '' : ' aria-label="'.$this->e($title).'"').'>'.$label.'</a>';
    }

    /** A link to a page that the script shows in a dialog, so that nobody loses their place. */
    public function look(string $label, string $action, array $params, string $class = 'btn', string $title = ''): string
    {
        return '<a href="'.$this->href($action, $params).'" class="'.$class.'" data-qm-view'.($title === '' ? '' : ' aria-label="'.$this->e($title).'"').'>'.$label.'</a>';
    }

    /**
     * This person's computers, the one that needs most first: each with a state, a word for it, and its agents.
     *
     * @param list<array> $devices from Devices::mine()
     */
    public function computers(array $devices): array
    {
        foreach ($devices as &$d) {
            $d['by_agent'] = Devices::byAgent($d);
            $worst = $d['by_agent'][0]['state'] ?? 'current';
            [$d['state'], $d['word']] = match (true) {
                $d['unseen'] => ['unseen', ''],
                $d['seen_at'] === 0 => ['behind', t('never asked yet')],
                $d['in_step'] => ['current', ''],
                default => [$worst === 'current' ? 'behind' : $worst, ''],
            };
        }
        unset($d);
        usort($devices, static fn (array $a, array $b): int => Devices::worse($a['state'], $b['state']));
        return $devices;
    }

    /** @return array{string, string, string} an icon, a name, and what it means where the name does not say it */
    public function kind(string $kind): array
    {
        return match ($kind) {
            'program' => ['terminal', t('Program'), ''], 'hook' => ['plug', t('Hook'), t('It runs by itself')], 'server' => ['server', t('Server'), t('An agent starts it')], 'tools' => ['key', t('Permissions'), t('Tools it allows')],
            'command' => ['bolt', t('Command'), t('It runs when the skill loads')], 'setting' => ['sliders', t('Setting'), ''], 'file' => ['file-o', t('File'), t('Something in it can start or read it')],
            'shell' => ['terminal', t('Told to run'), ''], 'address' => ['globe', t('Web address'), ''], 'secret' => ['key', t('Secret file'), ''], 'folder' => ['folder-o', t('Folder'), t('Outside the project')], default => ['file-o', $this->e($kind), ''],
        };
    }

    /** What is new and can run, in one sentence. Files that count only because something else runs are told apart. */
    public function news(array $risks, string $nothing = ''): string
    {
        return $this->counted(count(Risks::programs($risks)), count(array_filter($risks, static fn (array $r): bool => $r['kind'] === 'file')), $nothing);
    }

    public function counted(int $programs, int $files, string $nothing = ''): string
    {
        $next = $files === 1 ? t('1 file that something in it can start or read is new or changed.') : t('%d files that something in it can start or read are new or changed.', $files);
        if ($programs === 0) {
            return $files === 0 ? ($nothing === '' ? t('Nothing new that can run.') : $nothing) : $next;
        }
        return ($programs === 1 ? t('1 new thing can run.') : t('%d new things can run.', $programs)).($files === 0 ? '' : ' '.$next);
    }

    /** Things of the same kind together: kind => list. What runs comes first. @return array<string, list<array>> */
    public function kinds(array $risks): array
    {
        $order = array_fill_keys(['hook', 'server', 'command', 'program', 'tools', 'setting', 'file', 'secret', 'shell', 'folder', 'address'], []);
        foreach ($risks as $risk) {
            $order[$risk['kind']][] = $risk;
        }
        return array_filter($order);
    }

    /** One comparison, line by line. */
    public function patch(string $hunks): string
    {
        $html = '';
        foreach (explode("\n", rtrim($hunks, "\n")) as $line) {
            $tag = match ($line[0] ?? ' ') { '+' => 'ins', '-' => 'del', default => '' };
            $text = $this->raw($line);
            $html .= $tag !== '' ? "<$tag>$text</$tag>" : (str_starts_with($line, '@@') ? '<i>'.$text.'</i>' : '<span>'.($text === '' ? ' ' : $text).'</span>');
        }
        return '<pre class="qm-patch" tabindex="0">'.$html.'</pre>';
    }

    /**
     * Files by folder, for a tree: a folder is an array, a file is its row.
     *
     * @param list<array> $files with path
     */
    public function tree(array $files): array
    {
        $tree = [];
        foreach ($files as $file) {
            $at = &$tree;
            $parts = explode('/', $file['path']);
            $name = array_pop($parts);
            foreach ($parts as $part) {
                $at[$part.'/'] ??= [];
                $at = &$at[$part.'/'];
            }
            $at[$name] = $file;
            unset($at);
        }
        return $tree;
    }

    /** Which files are shown at once: a page with every line of a large package is of no use to anyone. */
    public function fits(array $files): array
    {
        $left = self::PATCHES_MAX;
        foreach ($files as &$file) {
            $size = strlen((string) $file['patch']);
            $file['shown'] = $file['patch'] !== null && $size <= $left;
            $file['shown'] && $left -= $size;
        }
        return $files;
    }
}
