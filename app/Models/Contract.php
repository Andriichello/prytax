<?php

namespace PryTax\Models;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Core\Models\BaseModel;
use Core\Models\Traits\Audited;
use Core\Models\Traits\TracksCreator;
use Database\Factories\ContractFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use PryTax\Enums\InvoiceDateFormat;
use PryTax\Models\Traits\BelongsToProfile;
use PryTax\Queries\TenantQuery;

/**
 * Class Contract.
 *
 * A service agreement with a client: its currency, payment terms, hourly rates by date and charge type, and the
 * template of the line items' description, such as "IT services in accordance with the Service Agreement {name} dated
 * {started_at:F j, Y}", which is expanded when an item is created (the item keeps the expanded text). Its subject,
 * such as "IT services", is the {services} of the invoices' payment purpose (design.md §4.1). A contract paid by
 * another company than the client, such as an agency, names that payer: its invoices are billed to the payer, with
 * the payer's details, while the client, its abbreviation and its invoice numbers stay the same.
 * Its invoice file name, such as "{surname}_{name}_Invoice_{year}_{month}", names the PDFs of its invoices
 * (InvoiceFileNamer), its date format writes their dates (InvoiceDateFormat), and they print the period on two
 * lines or, switched off, on one.
 *
 * @property int $id
 * @property int $profile_id
 * @property int $client_id
 * @property int|null $created_by_user_id
 * @property string $name
 * @property string|null $number
 * @property string|null $subject
 * @property Carbon $started_at
 * @property Carbon|null $ends_at
 * @property string $currency
 * @property int|null $payment_terms_days
 * @property string|null $description_template
 * @property string|null $invoice_file_name The template of its invoices' PDF names; null names them by the number.
 * @property InvoiceDateFormat|null $invoice_date_format How its invoices write dates; null writes the month as a word.
 * @property bool $invoice_period_wrapped Whether its invoices print the period on two lines (the default) or on one.
 * @property string|null $payer_name The company, which pays the invoices instead of the client; null bills the client.
 * @property string|null $payer_name_uk
 * @property string|null $payer_country
 * @property string|null $payer_vat_number
 * @property array{text: string}|null $payer_address The payer's address as invoices print it, line by line.
 * @property string|null $payer_tax_id
 * @property string|null $payer_email
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @property Client $client
 *
 * @method static TenantQuery query()
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Models
 */
#[UseFactory(ContractFactory::class)]
class Contract extends BaseModel
{
    use Audited;
    use BelongsToProfile;

    /** @use HasFactory<ContractFactory> */
    use HasFactory;

    use TracksCreator;

    /**
     * The attributes that are mass-assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'number',
        'subject',
        'started_at',
        'ends_at',
        'currency',
        'payment_terms_days',
        'description_template',
        'invoice_file_name',
        'invoice_date_format',
        'invoice_period_wrapped',
        'payer_name',
        'payer_name_uk',
        'payer_country',
        'payer_vat_number',
        'payer_address',
        'payer_tax_id',
        'payer_email',
        'is_active',
    ];

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'invoice_period_wrapped' => true,
        'is_active' => true,
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'started_at' => 'date:Y-m-d',
        'ends_at' => 'date:Y-m-d',
        'payment_terms_days' => 'int',
        'payer_address' => 'array',
        'invoice_date_format' => InvoiceDateFormat::class,
        'invoice_period_wrapped' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * Client of the contract.
     *
     * @return BelongsTo
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Hourly rates of the contract.
     *
     * @return HasMany
     */
    public function rates(): HasMany
    {
        return $this->hasMany(ContractRate::class)->orderBy('effective_from');
    }

    /**
     * Get the hourly rate in effect on the date for the charge type: the type's own one, or else the contract's
     * default one, or null, when there is neither.
     *
     * @param CarbonInterface $date
     * @param int|null $chargeTypeId
     *
     * @return string|null
     */
    public function rateFor(CarbonInterface $date, ?int $chargeTypeId = null): ?string
    {
        $rates = $this->rates()
            ->where('effective_from', '<=', $date->toDateString())
            ->reorder('effective_from', 'desc')
            ->get();

        $rate = ($chargeTypeId === null ? null : $rates->firstWhere('charge_type_id', $chargeTypeId))
            ?? $rates->firstWhere('charge_type_id', null);

        return $rate?->hourly_rate;
    }

    /**
     * Determine if the contract's invoices are paid by another company than the client.
     *
     * @return bool
     */
    public function hasPayer(): bool
    {
        return filled($this->payer_name);
    }

    /**
     * Get the payer as the party of an invoice, in the language of a document (the Ukrainian name in Ukrainian, when
     * it is filled in), or null, when the contract has no payer and its invoices are billed to the client.
     *
     * @param string $locale
     *
     * @return array{name: string, country: string|null, vat_number: string|null, tax_id: string|null, address: array|null, email: string|null}|null
     */
    public function payerIn(string $locale): ?array
    {
        if (!$this->hasPayer()) {
            return null;
        }

        return [
            'name' => ($locale === 'uk' ? $this->payer_name_uk : null) ?: $this->payer_name,
            'country' => $this->payer_country,
            'vat_number' => $this->payer_vat_number,
            'tax_id' => $this->payer_tax_id,
            'address' => $this->payer_address,
            'email' => $this->payer_email,
        ];
    }

    /**
     * Expand the description template with the contract's fields: `{name}`, `{number}` and dates in PHP's date
     * format, such as `{started_at:F j, Y}` (April 13, 2023). The template's "the {name}" reads naturally both with
     * and without a name, as the spaces around an empty field are collapsed.
     *
     * @return string
     */
    public function describe(): string
    {
        $template = $this->description_template ?? '';

        $text = preg_replace_callback('/\{(\w+)(?::([^}]+))?}/', function (array $match) {
            $value = $this->getAttribute($match[1]);

            if ($value instanceof CarbonInterface) {
                return $value->locale('en')->translatedFormat($match[2] ?? 'Y-m-d');
            }

            return (string) $value;
        }, $template);

        return trim((string) preg_replace('/\s{2,}/', ' ', (string) $text));
    }

    /**
     * Get the query builder of the model.
     *
     * @param mixed $query
     *
     * @return TenantQuery
     */
    public function newEloquentBuilder($query): TenantQuery
    {
        return new TenantQuery($query);
    }
}
