<?php

namespace App\Filament\Resources\Invoices\Actions;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Models\Invoice;
use App\Services\InvoiceService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

/**
 * Copy an invoice into a new one that is ready to finalize, then open the
 * copy. Offered on the invoice edit page and in the invoices table.
 */
class DuplicateInvoiceAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'duplicate';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label('Duplicate')
            ->icon('heroicon-o-document-duplicate')
            ->color('gray')
            ->visible(fn (Invoice $record): bool => $record->canBeDuplicated())
            ->requiresConfirmation()
            ->modalHeading('Duplicate Invoice')
            ->modalDescription('This will create a new invoice, dated today with the next invoice number, with the same details and line items. You can edit it before finalizing.')
            ->action(function (Invoice $record): void {
                try {
                    $copy = app(InvoiceService::class)->duplicate($record);
                } catch (\Exception $e) {
                    Notification::make()
                        ->danger()
                        ->title('Failed to duplicate invoice')
                        ->body($e->getMessage())
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Invoice duplicated')
                    ->body("Invoice {$copy->invoice_number} has been created and is ready to finalize.")
                    ->send();

                $this->redirect(InvoiceResource::getUrl('edit', ['record' => $copy]));
            });
    }
}
