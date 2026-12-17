<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Tests\Fixtures;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Vimatech\DocumentNumbering\Concerns\HasDocumentNumber;

/**
 * @property string $number
 * @property string $company_id
 * @property string $issued_on
 */
final class DatedInvoice extends Model
{
    use HasDocumentNumber;

    protected $table = 'invoices';

    protected $guarded = [];

    public $timestamps = false;

    protected string $documentNumberType = 'invoice';

    protected string $documentNumberScopeColumn = 'company_id';

    public function documentNumberDate(): DateTimeInterface
    {
        return CarbonImmutable::parse($this->issued_on);
    }
}
