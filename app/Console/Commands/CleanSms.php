<?php

namespace App\Console\Commands;

use App\Models\RequestAttachment;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Clears the trial data before go-live: every request (with its items, approvals, history and
 * attached files) and every user who is not a Superuser. With --stock it also empties the stock
 * (balances, Stock In documents, issue notes, ledger) and with --suppliers the supplier list.
 * Schools, departments, items, stores, roles and the approval chain are always kept.
 *
 * It only reports what it would do unless --run is given, and then asks once more.
 */
class CleanSms extends Command
{
    protected $signature = 'dcs:clean-sms
        {--run : Really delete. Without this the command only shows what would happen}
        {--keep-issued-stock : Leave issued items deducted from the stores (the default puts them back)}
        {--stock : Also clear all stock: balances, Stock In documents, issue notes and the ledger}
        {--suppliers : Also delete every supplier}
        {--reset-numbers : Start request and issue-note numbers again from 1}';

    protected $description = 'Remove all requests and every user who is not a Superuser';

    public function handle(): int
    {
        $superIds = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', 'Superuser')
            ->where('model_has_roles.model_type', (new User)->getMorphClass())
            ->pluck('model_has_roles.model_id')->map(fn ($id) => (int) $id)->unique()->values();

        if ($superIds->isEmpty()) {
            $this->error('No user has the Superuser role, so nothing was changed. Run dcs:restore-superuser first.');

            return self::FAILURE;
        }

        $keeper = (int) $superIds->first();
        $others = User::whereNotIn('id', $superIds)->orderBy('name')->get(['id', 'name', 'username', 'email']);
        $requestCount = DB::table('requests')->count();
        $attachments = DB::table('request_attachments')->pluck('path');
        $issueDocs = DB::table('inv_stock_documents')->where('type', 'issue')->pluck('id');
        $wipeStock = (bool) $this->option('stock');
        $restore = ! $wipeStock && ! $this->option('keep-issued-stock');

        $this->info('Superusers kept: '.User::whereIn('id', $superIds)->pluck('name')->implode(', '));
        $this->line("Users to delete: {$others->count()}");
        foreach ($others as $user) {
            $this->line("  - {$user->name} ({$user->username})");
        }
        $this->line("Requests to delete: {$requestCount} (with items, approvals, history and {$attachments->count()} attached files)");
        if ($wipeStock) {
            $this->line('Stock to clear: '.DB::table('inv_stock_documents')->count().' documents ('.$issueDocs->count().' issue notes), '
                .DB::table('inv_stock_ledger')->count().' ledger lines and '.DB::table('inv_stock_balances')->count().' balances');
        } else {
            $this->line('Stock issue documents tied to requests: '.$issueDocs->count().($restore ? ' (removed, and the items go back into the stores)' : ' (kept, detached from the requests; stock stays deducted)'));
            $this->line('Other stock documents made by deleted users are kept and handed to the first Superuser.');
        }
        if ($this->option('suppliers')) {
            $this->line('Suppliers to delete: '.DB::table('inv_suppliers')->count());
        }

        if (! $this->option('run')) {
            $this->warn('Nothing was changed. Back up the database, then run again with --run.');

            return self::SUCCESS;
        }

        if (! $this->confirm('This cannot be undone. Delete the data above?', false)) {
            $this->warn('Cancelled. Nothing was changed.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($others, $keeper, $issueDocs, $restore, $wipeStock) {
            if ($wipeStock) {
                // Order matters: the ledger and lines point at documents, documents at requests.
                DB::table('inv_stock_ledger')->delete();
                DB::table('inv_stock_document_lines')->delete();
                DB::table('inv_stock_documents')->delete();
                DB::table('inv_stock_balances')->delete();
            } else {
                $this->handleIssueDocuments($issueDocs, $keeper, $restore);
            }

            if ($this->option('suppliers')) {
                DB::table('inv_suppliers')->delete();
            }

            DB::table('requests')->delete(); // items, approvals, actions and attachments cascade

            $otherIds = $others->pluck('id')->all();
            if ($otherIds !== []) {
                // Stock that is kept stays on record under a Superuser's name.
                DB::table('inv_stock_documents')->whereIn('created_by', $otherIds)->update(['created_by' => $keeper]);
                DB::table('inv_stock_documents')->whereIn('confirmed_by', $otherIds)->update(['confirmed_by' => $keeper]);
                DB::table('inv_stock_documents')->whereIn('received_by', $otherIds)->update(['received_by' => $keeper]);

                $type = (new User)->getMorphClass();
                DB::table('model_has_roles')->where('model_type', $type)->whereIn('model_id', $otherIds)->delete();
                DB::table('model_has_permissions')->where('model_type', $type)->whereIn('model_id', $otherIds)->delete();
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->whereIn('user_id', $otherIds)->delete();
                }
                DB::table('users')->whereIn('id', $otherIds)->delete();
            }

            if ($this->option('reset-numbers')) {
                DB::table('request_sequences')->delete();
                if ($wipeStock) {
                    DB::table('inv_document_sequences')->delete();
                } elseif (DB::table('inv_stock_documents')->where('type', 'issue')->doesntExist()) {
                    DB::table('inv_document_sequences')->where('prefix', 'SOUT')->delete();
                }
            }
        });

        foreach ($attachments as $path) {
            @unlink(RequestAttachment::absolutePath($path));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->info('Done. Only the Superusers and the set-up data remain.');

        return self::SUCCESS;
    }

    /** @param Collection<int, int> $documentIds */
    private function handleIssueDocuments($documentIds, int $keeper, bool $restore): void
    {
        if ($documentIds->isEmpty()) {
            return;
        }

        if (! $restore) {
            DB::table('inv_stock_documents')->whereIn('id', $documentIds)->update(['request_id' => null]);

            return;
        }

        $entries = DB::table('inv_stock_ledger')->whereIn('document_id', $documentIds)->get();
        $touched = [];
        foreach ($entries as $entry) {
            // The issue was stored as negative quantity and value, so taking it off adds it back.
            DB::table('inv_stock_balances')
                ->where(['store_id' => $entry->store_id, 'item_id' => $entry->item_id])
                ->update([
                    'quantity' => DB::raw('quantity - ('.(float) $entry->quantity.')'),
                    'value' => DB::raw('value - ('.(float) $entry->value.')'),
                ]);
            $touched[$entry->store_id.'-'.$entry->item_id] = [$entry->store_id, $entry->item_id];
        }

        DB::table('inv_stock_ledger')->whereIn('document_id', $documentIds)->delete();
        DB::table('inv_stock_document_lines')->whereIn('document_id', $documentIds)->delete();
        DB::table('inv_stock_documents')->whereIn('id', $documentIds)->delete();

        // Later movements remember the balance after them; recount so the stock card adds up.
        foreach ($touched as [$storeId, $itemId]) {
            $running = 0.0;
            foreach (DB::table('inv_stock_ledger')->where(['store_id' => $storeId, 'item_id' => $itemId])->orderBy('id')->get(['id', 'quantity']) as $row) {
                $running = round($running + (float) $row->quantity, 3);
                DB::table('inv_stock_ledger')->where('id', $row->id)->update(['balance_after' => $running]);
            }
        }
    }
}
