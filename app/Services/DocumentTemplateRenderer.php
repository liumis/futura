<?php

namespace App\Services;

use App\Models\DocumentTemplate;

final class DocumentTemplateRenderer
{
    /**
     * Replace {{placeholders}} in a template string.
     *
     * @param  array<string, scalar|null>  $vars
     */
    public static function render(string $template, array $vars): string
    {
        $replacements = [];
        foreach ($vars as $key => $value) {
            $replacements['{{'.$key.'}}'] = $value === null ? '' : (string) $value;
        }

        return strtr($template, $replacements);
    }

    /**
     * @param  array<string, scalar|null>  $vars
     */
    public static function field(DocumentTemplate|array|null $template, string $name, array $vars = [], string $default = ''): string
    {
        $raw = $default;

        if ($template instanceof DocumentTemplate) {
            $raw = $template->field($name, $default);
        } elseif (is_array($template) && array_key_exists($name, $template)) {
            $raw = (string) $template[$name];
        }

        return self::render($raw, $vars);
    }
}
