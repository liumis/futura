<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentTemplate extends Model
{
    public const KEY_LEAVE_REQUEST_PRASYMAS = 'leave_request_prasymas';

    public const KEY_LEAVE_REQUEST_ISAKYMAS = 'leave_request_isakymas';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'key',
        'name',
        'category',
        'description',
        'fields',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fields' => 'array',
        ];
    }

    public static function findByKey(string $key): ?self
    {
        return self::query()->where('key', $key)->first();
    }

    /**
     * @return array<string, string>
     */
    public function fieldMap(): array
    {
        $fields = $this->fields;

        if (! is_array($fields)) {
            return [];
        }

        $out = [];
        foreach ($fields as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $out[$name] = (string) $value;
            }
        }

        return $out;
    }

    public function field(string $name, string $default = ''): string
    {
        $fields = $this->fieldMap();

        return array_key_exists($name, $fields) ? (string) $fields[$name] : $default;
    }
}
