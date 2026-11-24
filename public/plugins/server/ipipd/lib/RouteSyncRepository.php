<?php
namespace server\ipipd\lib;

interface RouteSyncRepository
{
    /** Mark a run as started and return the existing status row, if any. */
    public function start($startedAt);

    /** Persist the final state and counters for the completed run. */
    public function finish(array $result, $finishedAt);

    /** Active city-product mappings grouped by server and country. */
    public function activeMappings();

    /** Current singleton status row, or null when it has never run. */
    public function status();
}
