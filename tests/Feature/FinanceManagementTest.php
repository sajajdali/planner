<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceManagementTest extends TestCase
{
    use RefreshDatabase;


    public function test_existing_transaction_can_be_moved_to_another_owned_account(): void
    {
        $this->withSession(['_token' => 'finance-test-token'])->withHeader('X-CSRF-TOKEN', 'finance-test-token');
        $user = User::factory()->create();
        $dashboard = $this->actingAs($user)->getJson('/api/finance-dashboard?start=2026-07-01&end=2026-07-31')->assertOk()->json();
        $walletId = $dashboard['accounts'][0]['id'];
        $categoryId = collect($dashboard['expenseCategories'])->firstWhere('type', 'expense')['id'];
        $bankId = $this->postJson('/api/financial-accounts', [
            'name' => 'بانک تست', 'color' => '#2563EB', 'initial_balance' => 0,
        ])->assertOk()->json('id');
        $expenseId = $this->postJson('/api/expenses', [
            'title' => 'خرید', 'amount' => 100000, 'type' => 'expense',
            'expense_category_id' => $categoryId, 'financial_account_id' => $walletId,
            'expense_date' => '2026-07-27',
        ])->assertOk()->json('id');

        $this->putJson("/api/expenses/{$expenseId}/account", ['financial_account_id' => $bankId])
            ->assertOk()->assertJsonPath('financial_account_id', $bankId)
            ->assertJsonPath('account.name', 'بانک تست');

        $after = $this->getJson('/api/finance-dashboard?start=2026-07-01&end=2026-07-31')->assertOk()->json();
        $this->assertSame(0, collect($after['accounts'])->firstWhere('id', $walletId)['current_balance']);
        $this->assertSame(-100000, collect($after['accounts'])->firstWhere('id', $bankId)['current_balance']);
        $this->assertSame($bankId, $after['transactions'][0]['financial_account_id']);

        $otherUser = User::factory()->create();
        $this->actingAs($otherUser)->putJson("/api/expenses/{$expenseId}/account", ['financial_account_id' => $bankId])->assertNotFound();
    }

    public function test_obligation_payment_creates_monthly_finance_transaction(): void
    {
        $user = User::factory()->create();

        $obligation = $this->actingAs($user)
            ->postJson('/api/finance-obligations', [
                'type' => 'debt',
                'title' => 'بدهی تست',
                'party_name' => 'علی',
                'total_amount' => 500000,
                'due_date' => '2026-07-27',
            ])
            ->assertOk()
            ->json();

        $accountId = $this->actingAs($user)
            ->getJson('/api/financial-accounts')
            ->assertOk()
            ->json('0.id');

        $payment = $this->actingAs($user)
            ->postJson("/api/finance-obligations/{$obligation['id']}/pay", [
                'amount' => 200000,
                'paid_date' => '2026-07-27',
                'financial_account_id' => $accountId,
            ])
            ->assertOk()
            ->assertJsonPath('remaining_amount', 300000)
            ->assertJsonPath('status', 'active')
            ->json('payments.0');

        $this->actingAs($user)
            ->getJson('/api/finance-dashboard?start=2026-07-01&end=2026-07-31')
            ->assertOk()
            ->assertJsonPath('totals.expense', 200000)
            ->assertJsonPath('totals.debt', 300000)
            ->assertJsonPath('accounts.0.current_balance', -200000);

        $this->actingAs($user)
            ->deleteJson("/api/finance-obligation-payments/{$payment['id']}")
            ->assertOk()
            ->assertJsonPath('remaining_amount', 500000)
            ->assertJsonPath('paid_amount', 0)
            ->assertJsonPath('status', 'active');

        $this->actingAs($user)
            ->getJson('/api/finance-dashboard?start=2026-07-01&end=2026-07-31')
            ->assertOk()
            ->assertJsonPath('totals.expense', 0)
            ->assertJsonPath('totals.debt', 500000)
            ->assertJsonPath('accounts.0.current_balance', 0);
    }
}
