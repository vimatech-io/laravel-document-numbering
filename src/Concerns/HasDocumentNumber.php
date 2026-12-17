<?php

declare(strict_types=1);

namespace Vimatech\DocumentNumbering\Concerns;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Vimatech\DocumentNumbering\Exceptions\InvalidConfiguration;
use Vimatech\DocumentNumbering\Facades\Numbering;
use Vimatech\DocumentNumbering\NumberingManager;

/**
 * @mixin Model
 */
trait HasDocumentNumber
{
    public static function bootHasDocumentNumber(): void
    {
        static::creating(static function (Model $model): void {
            if (method_exists($model, 'assignDocumentNumber')) {
                $model->assignDocumentNumber();
            }
        });
    }

    /**
     * Gap-free only if the allocation and the INSERT commit together, so on one connection.
     *
     * @param  array{touch?: bool|null}  $options
     */
    public function save(array $options = []): bool
    {
        if (! $this->shouldWrapSaveForDocumentNumber()) {
            return parent::save($options);
        }

        $connection = $this->getConnection();

        if (! app(NumberingManager::class)->allocatesOn($connection)) {
            throw InvalidConfiguration::gapFreeAcrossConnections(static::class, $this->documentNumberType());
        }

        return (bool) $connection->transaction(
            fn (): bool => parent::save($options),
        );
    }

    public function assignDocumentNumber(): void
    {
        $column = $this->documentNumberColumn();

        if (! empty($this->getAttribute($column))) {
            return;
        }

        $this->setAttribute($column, Numbering::for(
            $this->documentNumberScope(),
            $this->documentNumberType(),
        )->next($this->documentNumberDate()));
    }

    /**
     * Null numbers the document by the current time.
     */
    public function documentNumberDate(): ?DateTimeInterface
    {
        return null;
    }

    public function documentNumberType(): string
    {
        $value = $this->documentNumberOption('documentNumberType');

        if (is_string($value) && $value !== '') {
            return $value;
        }

        throw new LogicException(sprintf(
            'Model [%s] uses HasDocumentNumber but does not define a document number type. '
            .'Set protected string $documentNumberType or override documentNumberType().',
            static::class,
        ));
    }

    public function documentNumberColumn(): string
    {
        $value = $this->documentNumberOption('documentNumberColumn');

        return is_string($value) && $value !== '' ? $value : 'number';
    }

    /**
     * A configured scope column without a value throws: the global scope would mix tenants.
     */
    public function documentNumberScope(): string
    {
        $column = $this->documentNumberOption('documentNumberScopeColumn');

        if (! is_string($column) || $column === '') {
            return 'default';
        }

        $value = $this->getAttribute($column);

        if (is_scalar($value) && (string) $value !== '') {
            return (string) $value;
        }

        throw new LogicException(sprintf(
            'Model [%s] must have attribute [%s] set before saving, as it scopes the document number.',
            static::class,
            $column,
        ));
    }

    protected function shouldWrapSaveForDocumentNumber(): bool
    {
        if ($this->exists) {
            return false;
        }

        if (! empty($this->getAttribute($this->documentNumberColumn()))) {
            return false;
        }

        $manager = app(NumberingManager::class);
        $type = $this->documentNumberType();

        return $manager->knows($type) && $manager->configFor($type)['gap_free'];
    }

    private function documentNumberOption(string $property): mixed
    {
        return property_exists($this, $property) ? $this->{$property} : null;
    }
}
