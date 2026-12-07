<?php

declare(strict_types=1);

namespace App\Http\Requests;

/**
 * A partial update of a host's menu item: the same fields as adding one, each checked only when it is sent.
 */
class UpdateHostMenuItemRequest extends StoreHostMenuItemRequest
{
    protected function presence(): string
    {
        return 'sometimes';
    }
}
