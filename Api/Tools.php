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
        ];
    }
}
