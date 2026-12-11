<?php

namespace App\Console\Commands;

use App\Models\Shareholder;
use App\Models\User;
use App\Services\ShareholderCertificateDocumentService;
use Illuminate\Console\Command;

class SyncSoleShareholderCommand extends Command
{
    protected $signature = 'shareholders:sync-sole
        {--name=Mayur Uniquoters Corp : Sole shareholder name}
        {--company-code=47-2461500 : Company / registration code}
        {--certificate=002 : Share certificate number}
        {--percent=100 : Ownership percent}
        {--pdf= : Absolute path to confirming share certificate PDF}
        {--keep-contact : Keep existing email/phone/bank on the updated row}';

    protected $description = 'Update the sole shareholder and optionally attach a confirming share certificate PDF';

    public function handle(): int
    {
        $name = (string) $this->option('name');
        $companyCode = (string) $this->option('company-code');
        $certificate = (string) $this->option('certificate');
        $percent = (float) $this->option('percent');
        $pdf = $this->option('pdf');

        $shareholder = Shareholder::query()->orderBy('id')->first();

        if ($shareholder === null) {
            $shareholder = new Shareholder;
        }

        $payload = [
            'name' => $name,
            'company_code' => $companyCode !== '' ? $companyCode : null,
            'certificate_number' => $certificate !== '' ? $certificate : null,
            'shareholder_percentage' => $percent,
        ];

        if (! $this->option('keep-contact') && ! $shareholder->exists) {
            $payload['email'] = null;
            $payload['phone'] = null;
            $payload['bank_account'] = null;
        }

        $shareholder->fill($payload)->save();
        $shareholder->makeSoleShareholder(deleteOthers: true);

        $this->info(sprintf(
            'Sole shareholder: #%d %s (%s%%)%s%s',
            $shareholder->getKey(),
            $shareholder->name,
            number_format((float) $shareholder->shareholder_percentage, 2),
            filled($shareholder->company_code) ? ', code '.$shareholder->company_code : '',
            filled($shareholder->certificate_number) ? ', cert #'.$shareholder->certificate_number : '',
        ));

        if (filled($pdf)) {
            $actor = User::query()->role('admin')->orderBy('id')->first()
                ?? User::query()->orderBy('id')->first();

            $document = ShareholderCertificateDocumentService::attachFromLocalPath(
                $shareholder->fresh(),
                (string) $pdf,
                $actor,
            );

            $this->info('Attached confirming document #'.$document->getKey().' — '.$document->name);
        }

        return self::SUCCESS;
    }
}
