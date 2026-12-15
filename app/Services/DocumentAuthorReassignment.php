<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class DocumentAuthorReassignment
{
    /**
     * Documents imported or saved under Liudas, and documents with no author,
     * are recorded as Deividas Arman's. Anyone else already set stays as they are.
     */
    public static function toDeividasArman(): int
    {
        $deividasId = User::query()
            ->where('name', 'Deividas')
            ->where('surname', 'Arman')
            ->value('id');

        if ($deividasId === null) {
            return 0;
        }

        $liudasId = User::query()
            ->where('name', 'Liudas')
            ->where('surname', 'Markevičius')
            ->value('id');

        return DB::table('documents')
            ->where(function ($query) use ($liudasId): void {
                $query->whereNull('user_uploaded_id');

                if ($liudasId !== null) {
                    $query->orWhere('user_uploaded_id', $liudasId);
                }
            })
            ->update(['user_uploaded_id' => $deividasId]);
    }
}
