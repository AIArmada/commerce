<?php

declare(strict_types=1);

namespace AIArmada\Docs\Facades;

use AIArmada\Docs\Data\DocData;
use AIArmada\Docs\Data\DocType;
use AIArmada\Docs\Runtime\DocumentRecords;
use AIArmada\Docs\States\DocStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;

/**
 * @method static string generateNumber(string $docType = 'invoice')
 * @method static string resolveStorageDiskForDocType(string $docType)
 * @method static \AIArmada\Docs\Models\Doc create(DocData $data)
 * @method static \AIArmada\Docs\Models\Doc createFromType(DocType $type, array<string, mixed> $data, ?Model $owner = null)
 * @method static \AIArmada\Docs\Models\Doc update(\AIArmada\Docs\Models\Doc $doc, array<string, mixed> $data, string $summary = 'Document updated')
 * @method static \AIArmada\Docs\Models\Doc convert(\AIArmada\Docs\Models\Doc $source, DocType $targetType, ?Model $owner = null)
 * @method static \AIArmada\Docs\Models\Doc clone(\AIArmada\Docs\Models\Doc $source, ?Model $owner = null)
 * @method static string generatePdf(\AIArmada\Docs\Models\Doc $doc, bool $save = true)
 * @method static string downloadPdf(\AIArmada\Docs\Models\Doc $doc)
 * @method static void markAsSent(\AIArmada\Docs\Models\Doc $doc, ?string $notes = null)
 * @method static void updateStatus(\AIArmada\Docs\Models\Doc $doc, DocStatus|string $status, ?string $notes = null)
 * @method static array{subtotal_minor: int, tax_amount_minor: int, total_minor: int} calculateTotals(array<int, array<string, mixed>> $items, int $discountAmountMinor = 0, ?string $currency = null)
 *
 * @see DocumentRecords
 */
class Doc extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return DocumentRecords::class;
    }
}
