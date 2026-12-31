<?php

namespace Kanboard\Plugin\Quartermaster\Api;

use Closure;
use Kanboard\Plugin\Quartermaster\Model\Quartermaster;

/** The names under which the JSON-RPC API and the MCP tools offer the services. No rule lives here. */
final class Tools
{
    /** @return array<string, Closure> procedure name => what runs it; parameter names are part of the API */
    public static function procedures(Quartermaster $app): array
    {
        $s = $app->service;
        $people = $app->people;
        $devices = $app->devices;
        return [
            'getQuartermasterPackages' => $s->packages(...),
            'getQuartermasterPackage' => $s->package(...),
            'getQuartermasterVersions' => $s->versions(...),
            'getQuartermasterVersion' => $s->version(...),
            'getQuartermasterFile' => $s->file(...),
            'getQuartermasterDifference' => $s->difference(...),
            'getQuartermasterHistory' => $s->history(...),
            'getQuartermasterToRelease' => $s->toRelease(...),
            'createQuartermasterPackage' => $s->create(...),
            'saveQuartermasterVersion' => $s->save(...),
            'replaceQuartermasterVersion' => $s->replace(...),
            'restoreQuartermasterVersion' => $s->restore(...),
            'releaseQuartermasterVersion' => $s->release(...),
            'recallQuartermasterVersion' => $s->recall(...),
            'setQuartermasterAgents' => $s->chooseAgents(...),
            'setQuartermasterAgentReview' => $s->agentReview(...),
            'deleteQuartermasterPackage' => $s->delete(...),
            'createQuartermasterPackageFromArchive' => $s->createFromArchive(...),
            'inspectQuartermasterSource' => $app->sources->look(...),
            'importQuartermasterSource' => $app->sources->import(...),
            'checkQuartermasterSource' => $app->sources->checkPackage(...),
            'setQuartermasterOwner' => $app->sources->own(...),
            'getQuartermasterProposals' => $app->proposals->proposals(...),
            'getQuartermasterProposal' => $app->proposals->proposal(...),
            'proposeQuartermasterChange' => $app->proposals->propose(...),
            'acceptQuartermasterProposal' => $app->proposals->accept(...),
            'declineQuartermasterProposal' => $app->proposals->decline(...),
            'getQuartermasterAssignments' => $people->assignments(...),
            'getQuartermasterProjectPackages' => $people->projectPackages(...),
            'assignQuartermasterPackage' => $people->assign(...),
            'unassignQuartermasterPackage' => $people->unassign(...),
            'getQuartermasterWaiting' => $people->waiting(...),
            'decideQuartermasterVersion' => $people->decide(...),
            'setQuartermasterUpdatesByItself' => $people->byItself(...),
            'getQuartermasterDevices' => $devices->mine(...),
            'createQuartermasterDevice' => $devices->create(...),
            'inviteQuartermasterDevice' => $devices->invite(...),
            'renameQuartermasterDevice' => $devices->rename(...),
            'setQuartermasterDevicePush' => $devices->mayPush(...),
            'revokeQuartermasterDevice' => $devices->revoke(...),
            'getQuartermasterOverview' => $devices->overview(...),
            'setQuartermasterQuietHours' => $devices->setQuietHours(...),
        ];
    }

    /** @return array<string, Closure> handler name in mcp-tools.json => what runs it */
    public static function handlers(Quartermaster $app): array
    {
        $s = $app->service;
        $people = $app->people;
        $devices = $app->devices;
        $proposals = $app->proposals;
        $sources = $app->sources;
        return [
            'list' => static fn (array $a): array => $s->packages($a['project_id'] ?? null, $a['search'] ?? ''),
            'package' => static fn (array $a): array => $s->package($a['package_id']),
            'versions' => static fn (array $a): array => $s->versions($a['package_id'], $a['before'] ?? 0),
            'files' => static fn (array $a): array => $s->version($a['package_id'], $a['version'] ?? 0),
            'file' => static fn (array $a): array => $s->file($a['package_id'], $a['path'], $a['version'] ?? 0),
            'compare' => static fn (array $a): array => $s->difference($a['package_id'], $a['from'] ?? 0, $a['version'] ?? 0),
            'events' => static fn (array $a): array => $s->history($a['package_id'], $a['before'] ?? 0),
            'create' => static fn (array $a): array => $s->create($a['name'], $a['files'], $a['project_id'] ?? 0, $a['note'] ?? ''),
            'save' => static fn (array $a): array => $s->save($a['package_id'], $a['base'], $a['files'] ?? [], $a['leave_out'] ?? [], $a['note'] ?? ''),
            'restore' => static fn (array $a): array => $s->restore($a['package_id'], $a['version']),
            'toRelease' => static fn (): array => $s->toRelease(),
            'release' => static fn (array $a): array => $s->release($a['package_id'], $a['version']),
            'recall' => static fn (array $a): array => $s->recall($a['package_id'], $a['version'], $a['reason'] ?? ''),
            'chooseAgents' => static fn (array $a): array => $s->chooseAgents($a['package_id'], $a['only'] ?? [], $a['not'] ?? []),
            'assignments' => static fn (array $a): array => $people->assignments($a['package_id']),
            'projectPackages' => static fn (array $a): array => $people->projectPackages($a['project_id']),
            'give' => static fn (array $a): array => $people->assign($a['package_id'], $a['scope'], $a['target'] ?? 0, $a['version'] ?? 0, $a['required'] ?? false),
            'withdraw' => static fn (array $a): array => $people->unassign($a['assignment_id']),
            'waitingForYou' => static fn (): array => $people->waiting(),
            'answer' => static fn (array $a): array => $people->decide($a['package_id'], $a['version'], $a['tree'], $a['accept'], $a['reason'] ?? ''),
            'devices' => static fn (): array => $devices->mine(),
            'rename' => static fn (array $a): array => $devices->rename($a['device_id'], $a['name']),
            'letPush' => static fn (array $a): array => $devices->mayPush($a['device_id'], $a['on']),
            'signOut' => static fn (array $a): array => $devices->revoke($a['device_id']),
            'stopUpdates' => static fn (array $a): array => $people->byItself($a['package_id'], false),
            'proposals' => static fn (array $a): array => $proposals->proposals($a['package_id'] ?? 0, $a['state'] ?? 'open'),
            'proposal' => static fn (array $a): array => $proposals->proposal($a['proposal_id']),
            'suggest' => static fn (array $a): array => $proposals->propose($a['package_id'], $a['base'], $a['title'], $a['files'] ?? [], $a['leave_out'] ?? [], $a['note'] ?? ''),
            'takeOver' => static fn (array $a): array => $proposals->accept($a['proposal_id']),
            'decline' => static fn (array $a): array => $proposals->decline($a['proposal_id'], $a['reason'] ?? ''),
            'look' => static fn (array $a): array => $sources->look($a['address'], $a['ref'] ?? '', $a['path'] ?? ''),
            'bringIn' => static fn (array $a): array => $sources->import($a['address'], $a['commit'], $a['paths'], $a['ref'] ?? '', $a['project_id'] ?? 0),
            'checkSource' => static fn (array $a): array => $sources->checkPackage($a['package_id'], $a['take'] ?? false),
            'owner' => static fn (array $a): array => $sources->own($a['package_id'], $a['owner'], $a['repo'] ?? '', $a['path'] ?? '', $a['ref'] ?? ''),
            'deletePackage' => static fn (array $a): array => $s->delete($a['package_id'], $a['name']),
        ];
    }
}
