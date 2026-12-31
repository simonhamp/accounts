<?php

use App\Enums\InvoiceStatus;
use App\Enums\TaxType;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Models\Invoice;
use App\Models\Person;
use App\Models\StripeTransaction;
use App\Models\User;
use App\Services\InvoiceService;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    $this->travelTo('2026-07-15 10:00:00');

    $this->person = Person::factory()->create([
        'invoice_prefix' => 'SH',
        'next_invoice_number' => 2,
    ]);

    $this->invoice = Invoice::factory()->paid()->for($this->person)->create([
        'invoice_number' => 'SH-00001',
        'invoice_date' => '2026-05-01',
        'due_date' => '2026-05-31',
        'customer_name' => 'Acme Corp',
        'pdf_path' => 'invoices/SH/2026/SH-00001.pdf',
        'pdf_path_en' => 'invoices/SH/2026/SH-00001-en.pdf',
        'generated_at' => now(),
        'generated_state_hash' => 'abc',
        'write_off_amount' => 500,
        'original_file_path' => 'imports/original.pdf',
        'extracted_data' => ['items' => []],
    ]);

    $this->invoice->items()->create([
        'stripe_transaction_id' => StripeTransaction::factory()->create()->id,
        'description' => 'Consulting',
        'quantity' => 2,
        'unit_price' => 5000,
        'total' => 10000,
        'tax_type' => TaxType::cases()[0],
        'tax_rate' => 7,
    ]);
    $this->invoice->save();
});

it('copies an invoice with a new number, date and line items', function () {
    $copy = app(InvoiceService::class)->duplicate($this->invoice->fresh());

    expect($copy->id)->not->toBe($this->invoice->id)
        ->and($copy->invoice_number)->toBe('SH-00002')
        ->and($copy->status)->toBe(InvoiceStatus::Reviewed)
        ->and($copy->invoice_date->toDateString())->toBe('2026-07-15')
        ->and($copy->due_date->toDateString())->toBe('2026-08-14')
        ->and($copy->period_month)->toBe(7)
        ->and($copy->customer_name)->toBe('Acme Corp')
        ->and($copy->total_amount)->toBe(10700)
        ->and($copy->amount_eur)->toBe(10700)
        ->and($copy->items)->toHaveCount(1)
        ->and($copy->items->first()->description)->toBe('Consulting')
        ->and($copy->items->first()->tax_amount)->toBe(700)
        ->and($this->person->fresh()->next_invoice_number)->toBe(3);
});

it('leaves behind everything tied to the original', function () {
    $copy = app(InvoiceService::class)->duplicate($this->invoice->fresh());

    foreach (['parent_invoice_id', 'pdf_path', 'pdf_path_en', 'generated_at', 'generated_state_hash', 'original_file_path', 'extracted_data', 'error_message'] as $attribute) {
        expect($copy->{$attribute})->toBeNull();
    }

    expect((int) $copy->write_off_amount)->toBe(0)
        ->and($copy->items->first()->stripe_transaction_id)->toBeNull();

    $original = $this->invoice->fresh();
    expect($original->status)->toBe(InvoiceStatus::Paid)
        ->and($original->invoice_number)->toBe('SH-00001')
        ->and($original->items->first()->stripe_transaction_id)->not->toBeNull();
});

it('keeps an invoice due on receipt due on receipt', function () {
    $this->invoice->update(['due_date' => null]);

    expect(app(InvoiceService::class)->duplicate($this->invoice->fresh())->due_date)->toBeNull();
});

it('duplicates from the edit page and opens the copy', function () {
    Livewire::test(EditInvoice::class, ['record' => $this->invoice->id])
        ->callAction('duplicate')
        ->assertNotified('Invoice duplicated')
        ->assertRedirect(EditInvoice::getUrl(['record' => Invoice::firstWhere('invoice_number', 'SH-00002')]));
});

it('duplicates from the invoices table', function () {
    Livewire::test(ListInvoices::class)
        ->callTableAction('duplicate', $this->invoice)
        ->assertNotified('Invoice duplicated');

    expect(Invoice::where('invoice_number', 'SH-00002')->exists())->toBeTrue();
});

it('reports a failure without using up an invoice number', function () {
    Invoice::factory()->for($this->person)->create([
        'invoice_number' => 'SH-00002',
        'invoice_date' => '2026-08-01',
    ]);
    $this->person->update(['next_invoice_number' => 3]);

    Livewire::test(EditInvoice::class, ['record' => $this->invoice->id])
        ->callAction('duplicate')
        ->assertNotified('Failed to duplicate invoice');

    expect(Invoice::count())->toBe(2)
        ->and($this->person->fresh()->next_invoice_number)->toBe(3);
});

it('does not offer to duplicate credit notes or invoices without a person', function () {
    $creditNote = Invoice::factory()->for($this->person)->create(['invoice_number' => 'SH-00002', 'invoice_date' => '2026-07-01', 'total_amount' => -5000]);
    $unassigned = Invoice::factory()->pending()->create();

    Livewire::test(ListInvoices::class)
        ->assertTableActionHidden('duplicate', $creditNote)
        ->assertTableActionHidden('duplicate', $unassigned);

    expect(fn () => app(InvoiceService::class)->duplicate($creditNote))->toThrow(Exception::class);
});
