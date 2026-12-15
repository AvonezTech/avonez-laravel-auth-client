<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Remove the duplicate memberships written before the sync matched rows
     * one at a time. The unique index over
     * (organization_id, branch_id, user_id) never matched an organization
     * wide membership, because the database treats a null branch_id as
     * distinct, so every login inserted the same membership again.
     *
     * The oldest row of each group is kept; the sync refreshes its designation
     * and admin flag on the next login.
     */
    public function up(): void
    {
        $seen = [];
        $duplicateIds = [];

        DB::table('organization_user')
            ->select(['id', 'organization_id', 'branch_id', 'user_id'])
            ->orderBy('id')
            ->each(function (object $membership) use (&$seen, &$duplicateIds): void {
                $key = implode(':', [
                    $membership->organization_id ?? 'null',
                    $membership->branch_id ?? 'null',
                    $membership->user_id ?? 'null',
                ]);

                if (isset($seen[$key])) {
                    $duplicateIds[] = $membership->id;

                    return;
                }

                $seen[$key] = true;
            });

        foreach (array_chunk($duplicateIds, 500) as $chunk) {
            DB::table('organization_user')->whereIn('id', $chunk)->delete();
        }
    }

    /**
     * Deleted duplicates carry no information that could be restored.
     */
    public function down(): void
    {
        //
    }
};
