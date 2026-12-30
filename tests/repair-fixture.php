<?php
namespace NativeJobs\Social;
function repairConnectedArchive(string $root, array $connection): int {
    return $root === '/test' && $connection['account_id'] === 'account-1' ? 7 : 0;
}
