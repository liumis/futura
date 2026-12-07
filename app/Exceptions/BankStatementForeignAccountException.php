<?php

namespace App\Exceptions;

class BankStatementForeignAccountException extends BankStatementXmlException
{
    public static function forAccount(?string $iban): self
    {
        $label = filled($iban) ? trim((string) $iban) : 'unknown';

        return new self(
            'This statement is not a My Company bank account ('.$label
            .'). Nothing was imported and no SharePoint file was created — add the IBAN under My Company only if it belongs to this company.'
        );
    }
}
