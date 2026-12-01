<?php

namespace App\Exceptions;

class BankStatementDuplicateException extends BankStatementXmlException
{
    public static function alreadyImportedFile(?string $existingFilename = null): self
    {
        $suffix = filled($existingFilename) ? ' as “'.$existingFilename.'”' : '';

        return new self(
            'This PDF was already imported successfully'.$suffix
            .'. Nothing new to add — open Bank statements and pick the statement month (or All months), then Refresh.'
        );
    }

    public static function allLinesAlreadyImported(): self
    {
        return new self(
            'All lines from this file are already in Bank statements. Nothing new to import — check the month filter (or All months) and Refresh.'
        );
    }
}
