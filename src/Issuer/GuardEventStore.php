<?php

declare(strict_types=1);

namespace AuthSign\Issuer;

/**
 * Where the issuer keeps the denials reported by the API guards ({@see GuardEventIntake}).
 */
interface GuardEventStore
{
    /**
     * Store one validated batch.
     *
     * @param list<array{at:int,client_id:?string,reason:string,route:string,method:string,required_scope:?string,ip:?string,jti:?string}> $events
     */
    public function store(string $reporter, string $api, string $apiVersion, int $receivedAt, array $events): void;

    /** Delete rows reported before $before, in batches; returns the number deleted. */
    public function purge(int $before, int $batch = 5000): int;
}
