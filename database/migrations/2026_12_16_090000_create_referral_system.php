<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Systeme de parrainage (16/12/2026).
 *  - users : code personnel, parrain, etape « code de parrainage » franchie ou non, solde des gains.
 *  - referral_commissions : une commission par transaction (unique), avec son cycle de vie.
 *  - referral_ledger : journal de toutes les operations financieres (jamais modifie, seulement ajoute).
 *  - referral_withdrawals : demandes de retrait des gains.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('referral_code', 20)->nullable()->unique()->after('apple_id');
            $table->foreignId('referred_by')->nullable()->after('referral_code')->constrained('users')->nullOnDelete();
            $table->timestamp('referred_at')->nullable()->after('referred_by');
            $table->timestamp('referral_step_done_at')->nullable()->after('referred_at');
            $table->decimal('referral_balance', 12, 2)->default(0)->after('referral_step_done_at');
        });

        Schema::create('referral_commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('referee_id')->constrained('users')->cascadeOnDelete();
            // Transaction a l'origine de la commission (commande pour l'instant) : une seule commission par transaction.
            $table->string('source_type', 30);
            $table->unsignedBigInteger('source_id');
            $table->decimal('base_amount', 12, 2);
            $table->decimal('rate', 5, 2);
            $table->decimal('amount', 12, 2);
            // pending : transaction payee mais pas encore aboutie ; available : creditee au solde ;
            // cancelled : transaction annulee/echouee avant credit ; reversed : creditee puis reprise (remboursement).
            $table->string('status', 20)->default('pending');
            $table->timestamp('available_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reason')->nullable();
            $table->timestamps();
            $table->unique(['source_type', 'source_id']);
            $table->index(['referrer_id', 'status']);
        });

        Schema::create('referral_withdrawals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('method', 30);
            $table->string('phone', 30);
            // pending -> paid (verse par l'admin) ou rejected (montant rendu au solde)
            $table->string('status', 20)->default('pending');
            $table->string('payout_reference')->nullable();
            $table->string('admin_note')->nullable();
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        Schema::create('referral_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // commission_credit, commission_reversal, withdrawal_hold, withdrawal_release
            $table->string('type', 30);
            $table->decimal('amount', 12, 2);          // signe : + credit, - debit
            $table->decimal('balance_after', 12, 2);
            $table->foreignId('commission_id')->nullable()->constrained('referral_commissions')->nullOnDelete();
            $table->foreignId('withdrawal_id')->nullable()->constrained('referral_withdrawals')->nullOnDelete();
            $table->string('description');
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });

        // Comptes existants : ils ne passent pas par l'etape d'inscription, et chacun recoit son code.
        DB::table('users')->update(['referral_step_done_at' => now()]);
        DB::table('users')->whereNull('referral_code')->orderBy('id')->select('id', 'name')->chunkById(200, function ($users) {
            foreach ($users as $u) {
                DB::table('users')->where('id', $u->id)->update(['referral_code' => \App\Services\ReferralService::newCode($u->name)]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referral_ledger');
        Schema::dropIfExists('referral_withdrawals');
        Schema::dropIfExists('referral_commissions');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('referred_by');
            $table->dropUnique(['referral_code']);
            $table->dropColumn(['referral_code', 'referred_at', 'referral_step_done_at', 'referral_balance']);
        });
    }
};
