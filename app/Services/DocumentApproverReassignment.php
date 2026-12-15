<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DocumentApproverReassignment
{
    /**
     * Documents that still name Liudas Markevičius as the approver are recorded
     * as Deividas Arman's. Company contact follows when it still names the IT account.
     *
     * @return array{approvals: int, company_contact: bool}
     */
    public static function toDeividasArman(): array
    {
        $deividas = self::deividas();
        $liudasId = self::liudasId();

        if ($deividas === null) {
            return ['approvals' => 0, 'company_contact' => false];
        }

        $approvals = 0;
        $deividasId = (int) $deividas->getKey();

        if (
            $liudasId !== null
            && Schema::hasTable('documents')
            && Schema::hasColumn('documents', 'user_approved_id')
        ) {
            $approvals += DB::table('documents')
                ->where('user_approved_id', $liudasId)
                ->update(['user_approved_id' => $deividasId]);
        }

        if (
            $liudasId !== null
            && Schema::hasTable('document_approvers')
            && Schema::hasColumn('document_approvers', 'user_id')
        ) {
            $documentIdsWithDeividas = DB::table('document_approvers')
                ->where('user_id', $deividasId)
                ->pluck('document_id')
                ->all();

            if ($documentIdsWithDeividas !== []) {
                $approvals += DB::table('document_approvers')
                    ->where('user_id', $liudasId)
                    ->whereIn('document_id', $documentIdsWithDeividas)
                    ->delete();
            }

            $approvals += DB::table('document_approvers')
                ->where('user_id', $liudasId)
                ->update(['user_id' => $deividasId]);
        }

        return [
            'approvals' => $approvals,
            'company_contact' => self::updateCompanyContact($deividas),
        ];
    }

    private static function updateCompanyContact(User $deividas): bool
    {
        if (! Schema::hasTable('company_settings')) {
            return false;
        }

        $company = CompanySetting::instance();
        $name = self::fold((string) ($company->contact_name ?? ''));
        $email = self::fold((string) ($company->contact_email ?? ''));

        $isItContact = $name === ''
            || str_contains($name, 'liudas')
            || str_contains($name, 'markevic')
            || str_contains($email, 'liumis');

        if (! $isItContact) {
            return false;
        }

        $company->forceFill([
            'contact_name' => trim($deividas->name.' '.$deividas->surname),
            'contact_email' => filled($deividas->email) ? (string) $deividas->email : $company->contact_email,
        ])->save();

        return true;
    }

    private static function deividas(): ?User
    {
        return User::query()
            ->where('name', 'Deividas')
            ->where('surname', 'Arman')
            ->orderBy('id')
            ->first();
    }

    private static function liudasId(): ?int
    {
        $id = User::query()
            ->where('name', 'Liudas')
            ->where('surname', 'Markevičius')
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    private static function fold(string $value): string
    {
        return strtr(mb_strtolower(trim($value)), [
            'ą' => 'a',
            'č' => 'c',
            'ę' => 'e',
            'ė' => 'e',
            'į' => 'i',
            'š' => 's',
            'ų' => 'u',
            'ū' => 'u',
            'ž' => 'z',
        ]);
    }
}
