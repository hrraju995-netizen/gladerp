<?php

namespace App;

use Illuminate\Database\Connection;

/** No concrete implementation or container binding exists: posting remains disabled. */
interface StockPostingAuthorization
{
    /**
     * Must throw unless current authenticated actor/MFA, explicit stage permission,
     * warehouse scope, locked approved source/version/line/quantity and independent
     * approver are verified on this transaction's primary connection. Caller strings
     * are not proof. Validate posting dates/periods, opening evidence and costing
     * prerequisites; reject unsupported multi-line documents until atomic batching
     * exists. Replays also need current authorization. Never accept a request boolean
     * as approval. Implementations must use a common reviewed lock order.
     */
    public function authorize(Connection $connection, StockPostingRequest $request): void;
}
