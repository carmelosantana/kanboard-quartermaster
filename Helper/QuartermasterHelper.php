<?php

namespace Kanboard\Plugin\Quartermaster\Helper;

use Kanboard\Core\Base;
use Kanboard\Plugin\Quartermaster\Model\Quartermaster;
use Kanboard\Plugin\Quartermaster\Model\Risks;

/** The small pieces the pages are made of. Everything a skill says goes through e(): it is never markup. */
final class QuartermasterHelper extends Base
{
    private const ICONS = [
        'ok' => 'M3 8.5l3.2 3L13 4.5', 'clock' => 'M8 2a6 6 0 100 12A6 6 0 008 2zM8 5v3.3l2.2 1.4', 'ask' => 'M2 2.8h12v8.4H8.6L5.4 14v-2.8H2zM5 5.8h6M5 8.2h4', 'edit' => 'M3 13l.8-3.2L11 2.6l2.4 2.4-7.2 7.2zM9.6 4l2.4 2.4',
        'warn' => 'M8 2.2l6.2 11.2H1.8zM8 6.5v3M8 11.4v.2', 'off' => 'M4 4l8 8M12 4l-8 8', 'none' => 'M4 8h8', 'moon' => 'M12.8 9.6A5.4 5.4 0 016.4 3.2a5.4 5.4 0 106.4 6.4z', 'run' => 'M5 3l7 5-7 5z', 'plus' => 'M8 3v10M3 8h10',
    ];
    /** The states, in the words of the API. A state is always a drawing and a word; colour only helps. */
    private const STATES = [
        'current' => ['good', 'ok'], 'behind' => ['busy', 'clock'], 'waiting' => ['busy', 'ask'], 'edited' => ['busy', 'edit'], 'conflict' => ['bad', 'warn'], 'declined' => ['dim', 'off'], 'unsupported' => ['dim', 'none'], 'failed' => ['bad', 'warn'], 'unseen' => ['dim', 'moon'],
        'released' => ['good', 'ok'], 'saved' => ['busy', 'clock'], 'recalled' => ['bad', 'off'], 'open' => ['busy', 'ask'], 'accepted' => ['good', 'ok'], 'merged' => ['good', 'ok'], 'withdrew' => ['dim', 'off'], 'new' => ['busy', 'plus'], 'changed' => ['busy', 'edit'], 'same' => ['good', 'ok'], 'refused' => ['bad', 'off'],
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

    public function icon(string $name): string
    {
        return '<svg class="qm-ic" viewBox="0 0 16 16" aria-hidden="true"><path d="'.self::ICONS[$name].'"/></svg>';
    }

    public function chip(string $state, string $word = ''): string
    {
        [$tone, $icon] = self::STATES[$state] ?? ['dim', 'none'];
        return '<span class="qm-chip" data-tone="'.$tone.'" data-state="'.$this->e($state).'">'.$this->icon($icon).($word !== '' ? $word : $this->word($state)).'</span>';
    }

    public function word(string $state): string
    {
        return match ($state) {
            'current' => t('current'), 'behind' => t('behind'), 'waiting' => t('waiting'), 'edited' => t('edited'), 'conflict' => t('conflict'), 'declined' => t('declined'), 'unsupported' => t('unsupported'), 'failed' => t('failed'), 'unseen' => t('unseen'),
            'released' => t('released'), 'saved' => t('not released'), 'recalled' => t('taken back'), 'open' => t('open'), 'accepted' => t('taken over'), 'merged' => t('arrived'), 'withdrew' => t('withdrawn'), 'new' => t('new'), 'changed' => t('changed'), 'same' => t('no change'), 'refused' => t('not usable'),
            default => $this->e($state),
        };
    }

    /** What a state means for the person who reads it. */
    public function means(string $state): string
    {
        return match ($state) {
            'behind' => t('The next sync brings it.'), 'waiting' => t('A newer version needs your yes.'), 'edited' => t('Someone changed it on this computer.'), 'conflict' => t('It was changed on this computer, and there is a newer version.'), 'declined' => t('You said no to the newest version.'),
            'unsupported' => t('An agent there cannot take all of it.'), 'failed' => t('The last try did not work.'), 'unseen' => t('This computer has been quiet too long to say.'), default => '',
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
            $minutes < 720 => intdiv($minutes, 60) === 1 ? t('1 hour ago') : t('%d hours ago', intdiv($minutes, 60)),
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

    public function kind(string $kind): string
    {
        return match ($kind) {
            'program' => t('A program'), 'hook' => t('A hook: it runs by itself'), 'server' => t('A server an agent starts'), 'tools' => t('Allows an agent to use tools'), 'command' => t('Runs a command when the skill loads'), 'setting' => t('A setting'), 'file' => t('A file that something in it can start or read'),
            'shell' => t('Tells an agent to run'), 'address' => t('Names an address'), 'secret' => t('Names a file with secrets'), 'folder' => t('Names a folder outside the project'), default => $this->e($kind),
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
