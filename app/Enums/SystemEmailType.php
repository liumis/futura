<?php

namespace App\Enums;

enum SystemEmailType: string
{
    case FulfillmentOrder = 'fulfillment_order';
    case OrderShipped = 'order_shipped';
    case WarehouseOrder = 'warehouse_order';
    case CustomsDocs = 'customs_docs';
    case Invoice = 'invoice';
    case Payslip = 'payslip';
    case BonusApproval = 'bonus_approval';
    case BusinessTripApproval = 'business_trip_approval';
    case PaymentReportApproval = 'payment_report_approval';
    case EmployeeDocument = 'employee_document';
    case Document = 'document';
    case DocumentConfirmation = 'document_confirmation';
    case DocumentExpiration = 'document_expiration';
    case ContractExpiration = 'contract_expiration';
    case DokobitSigningInvite = 'dokobit_signing_invite';
    case TaskStatusChanged = 'task_status_changed';
    case TaskComment = 'task_comment';
    case PasswordReset = 'password_reset';
    case DraftOrderReminder = 'draft_order_reminder';
    case ReservationCreated = 'reservation_created';
    case ReservationReady = 'reservation_ready';
    case ReservationCancelled = 'reservation_cancelled';

    public function label(): string
    {
        return match ($this) {
            self::FulfillmentOrder => 'Fulfillment order (warehouse)',
            self::OrderShipped => 'Order shipped (customer)',
            self::WarehouseOrder => 'Factory order (supplier)',
            self::CustomsDocs => 'Customs documents',
            self::Invoice => 'Invoice',
            self::Payslip => 'Payslip PDF',
            self::BonusApproval => 'Bonus approval',
            self::BusinessTripApproval => 'Business trip approval',
            self::PaymentReportApproval => 'Payment report approval',
            self::EmployeeDocument => 'Employee document',
            self::Document => 'Document email',
            self::DocumentConfirmation => 'Document confirmation',
            self::DocumentExpiration => 'Document expiration',
            self::ContractExpiration => 'Fixed-term contract ending',
            self::DokobitSigningInvite => 'Dokobit signing invite',
            self::TaskStatusChanged => 'Task status changed',
            self::TaskComment => 'Task comment',
            self::PasswordReset => 'Password reset',
            self::DraftOrderReminder => 'Draft order reminder',
            self::ReservationCreated => 'Reservation created (customer)',
            self::ReservationReady => 'Reservation ready (customer)',
            self::ReservationCancelled => 'Reservation cancelled (customer)',
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::FulfillmentOrder, self::OrderShipped, self::WarehouseOrder, self::CustomsDocs, self::ReservationCreated, self::ReservationReady, self::ReservationCancelled => 'Orders & stock',
            self::Invoice => 'Finances',
            self::Payslip, self::BonusApproval, self::BusinessTripApproval, self::PaymentReportApproval, self::EmployeeDocument, self::Document, self::DocumentConfirmation, self::DocumentExpiration, self::ContractExpiration, self::DokobitSigningInvite => 'HR & documents',
            self::TaskStatusChanged, self::TaskComment => 'Tasks',
            self::PasswordReset, self::DraftOrderReminder => 'Auth & reminders',
        };
    }

    /**
     * @return array<string, bool>
     */
    public static function defaultToggles(): array
    {
        $toggles = [];

        foreach (self::cases() as $case) {
            $toggles[$case->value] = true;
        }

        return $toggles;
    }
}
