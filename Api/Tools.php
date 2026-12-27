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
            'proposeQuartermasterChange' => static fn (mixed $package_id, mixed $base, mixed $title, mixed $files = [], mixed $leave_out = [], mixed $note = ''): array => $app->proposals->propose($package_id, $base, $title, $files, $leave_out, $note),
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
            'revokeQuartermasterDevice' => $devices->revoke(...),
            'getQuartermasterOverview' => $devices->overview(...),
            'setQuartermasterQuietHours' => $devices->setQuietHours(...),
        ];
    }
}
