<?php

declare(strict_types=1);

namespace AIArmada\Customers\Features\Identity\Queries;

use AIArmada\Customers\Data\CustomerNoteData;
use AIArmada\Customers\Features\Identity\Models\CustomerNote;

final readonly class CustomerNoteDataMapper
{
    public function fromCustomerNote(CustomerNote $note): CustomerNoteData
    {
        return new CustomerNoteData(
            id: $note->id,
            customer_id: $note->customer_id,
            content: $note->content,
            is_internal: $note->is_internal,
            is_pinned: $note->is_pinned,
            created_by: $note->created_by,
        );
    }
}
