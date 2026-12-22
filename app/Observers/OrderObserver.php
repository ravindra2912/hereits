<?php

namespace App\Observers;

use App\Models\Business;
use App\Models\BusinessSetting;
use App\Models\BusinessUser;
use App\Models\Order;
use App\Models\User;
use App\Services\CreditService;
use App\Services\FirebaseNotificationService;
use App\Services\WhatsAppMessageContentService;
use App\Services\WhatsAppService;
use App\Traits\SendsWhatsAppAlerts;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class OrderObserver
{
    use SendsWhatsAppAlerts;
    /**
     * Handle the Order "created" event.
     */
    public function created(Order $order): void
    {
        try {
            $orderDetails = $this->loadOrderDetails($order->id);
            if (!$orderDetails || !$orderDetails->business) {
                return;
            }

            $business = $orderDetails->business;
            $orderRef = $orderDetails->invoice_number ?: (string) $orderDetails->id;
            $customerName = $orderDetails->customer_name ?: 'Customer';
            $formattedTotal = number_format((float) $orderDetails->total, 2);
            $sourceLabel = $this->formatOrderSource($orderDetails->order_source);
            $actorId = $this->resolveActorId();
            $normalizedStatus = strtolower((string) $orderDetails->order_status);

            $baseData = [
                'type' => 'order_created',
                'event_type' => 'order_created',
                'order_id' => (string) $orderDetails->id,
                'business_id' => (string) $business->id,
                'invoice_number' => (string) $orderRef,
                'order_status' => $normalizedStatus,
                'order_source' => (string) $orderDetails->order_source,
            ];

            // 1. Notify Customer (if linked to a user account)
            $customerUser = $this->resolveCustomerUser($orderDetails);
            if ($customerUser) {
                FirebaseNotificationService::sendToUser(
                    user: $customerUser,
                    title: 'Order Placed Successfully',
                    message: "Your order #{$orderRef} with {$business->name} for ₹{$formattedTotal} has been placed.",
                    redirectUrl: route('account.order.details', $orderDetails->id),
                    data: $baseData
                );
            }

            // 2. Notify Business Owner
            FirebaseNotificationService::sendToBusiness(
                business: $business,
                title: 'New Order Received',
                message: "New {$sourceLabel} order #{$orderRef} (₹{$formattedTotal}) from {$customerName}.",
                redirectUrl: $this->getBusinessOrderUrl($business->id, $orderDetails->id),
                data: $baseData
            );

            // 3. Notify Eligible POS & Business Staff (excluding owner and creator)
            $excludedUserIds = array_filter([
                (int) $business->owner_id,
                $actorId,
            ]);

            $staffRecipients = $this->getEligibleStaffRecipients($orderDetails, $excludedUserIds);
            foreach ($staffRecipients as $recipient) {
                $isAssigned = $orderDetails->assign_to && (int) $orderDetails->assign_to === (int) $recipient['user']->id;
                $staffTitle = $isAssigned ? 'New Order Assigned' : 'New Order Received';
                $staffMessage = $isAssigned
                    ? "Order #{$orderRef} (₹{$formattedTotal}) from {$customerName} has been assigned to you."
                    : "New {$sourceLabel} order #{$orderRef} (₹{$formattedTotal}) from {$customerName}.";

                FirebaseNotificationService::sendToUser(
                    user: $recipient['user'],
                    title: $staffTitle,
                    message: $staffMessage,
                    redirectUrl: $recipient['redirect_url'],
                    data: $baseData
                );
            }

            // 4. Send two-sided WhatsApp alerts (deducting credit once if enabled & sent)
            if ($this->sendOrderCreatedWhatsappAlerts($orderDetails, $business, $customerUser)) {
                $order->forceFill(['is_whatsapp_alert' => true])->saveQuietly();
            }
        } catch (\Throwable $e) {
            Log::error('Error sending order created notifications: ' . $e->getMessage(), [
                'order_id' => $order->id ?? null,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Handle the Order "updated" event.
     */
    public function updated(Order $order): void
    {
        try {
            $statusChanged = $order->wasChanged('order_status')
                && strtolower((string) $order->getOriginal('order_status')) !== strtolower((string) $order->order_status);
            $paymentChanged = $order->wasChanged('payment_status')
                && strtolower((string) $order->getOriginal('payment_status')) !== strtolower((string) $order->payment_status);
            $manualPaymentSubmitted = $order->wasChanged('transaction_id')
                && !$paymentChanged
                && !empty($order->transaction_id)
                && strtolower((string) $order->payment_status) === 'pending';
            $assignChanged = $order->wasChanged('assign_to')
                && (int) ($order->getOriginal('assign_to') ?? 0) !== (int) ($order->assign_to ?? 0);
            $totalChanged = !$statusChanged
                && !$paymentChanged
                && !$manualPaymentSubmitted
                && !$assignChanged
                && $order->wasChanged('total');

            if (!$statusChanged && !$paymentChanged && !$manualPaymentSubmitted && !$assignChanged && !$totalChanged) {
                return;
            }

            $orderDetails = $this->loadOrderDetails($order->id);
            if (!$orderDetails || !$orderDetails->business) {
                return;
            }

            $business = $orderDetails->business;
            $actorId = $this->resolveActorId();
            $customerUser = $this->resolveCustomerUser($orderDetails);

            if ($statusChanged) {
                $this->notifyOrderStatusChanged($orderDetails, $business, $customerUser, $actorId);
            }

            if ($paymentChanged) {
                $this->notifyPaymentStatusChanged($orderDetails, $business, $customerUser, $actorId);
            } elseif ($manualPaymentSubmitted) {
                $this->notifyManualPaymentSubmitted($orderDetails, $business, $customerUser, $actorId);
            }

            if ($assignChanged && !empty($orderDetails->assign_to)) {
                $this->notifyOrderAssigned($orderDetails, $business, $actorId);
            }

            if ($totalChanged) {
                $this->notifyOrderTotalUpdated($orderDetails, $business, $customerUser, $actorId);
            }
        } catch (\Throwable $e) {
            Log::error('Error sending order updated notifications: ' . $e->getMessage(), [
                'order_id' => $order->id ?? null,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Handle the Order "deleted" event.
     */
    public function deleted(Order $order): void
    {
        try {
            $orderDetails = Order::withTrashed()
                ->select('id', 'business_id', 'customer_id', 'business_customer_id', 'assign_to', 'created_user_id', 'invoice_number', 'customer_name', 'total', 'order_status')
                ->with([
                    'business:id,owner_id,name,slug',
                    'customer:id,first_name,last_name,email,fcm_token',
                    'businessCustomer:id,customer_id',
                    'businessCustomer.customer:id,first_name,last_name,email,fcm_token',
                    'assignedTo:id,first_name,last_name,fcm_token,status',
                ])
                ->find($order->id);

            if (!$orderDetails || !$orderDetails->business) {
                return;
            }

            $business = $orderDetails->business;
            $orderRef = $orderDetails->invoice_number ?: (string) $orderDetails->id;
            $customerName = $orderDetails->customer_name ?: 'Customer';
            $actorId = $this->resolveActorId();

            $data = [
                'type' => 'order_deleted',
                'event_type' => 'order_deleted',
                'order_id' => (string) $orderDetails->id,
                'business_id' => (string) $business->id,
                'invoice_number' => (string) $orderRef,
            ];

            $customerUser = $this->resolveCustomerUser($orderDetails);
            if ($customerUser && (!$actorId || $customerUser->id !== $actorId)) {
                FirebaseNotificationService::sendToUser(
                    user: $customerUser,
                    title: 'Order Removed',
                    message: "Your order #{$orderRef} with {$business->name} has been removed.",
                    redirectUrl: route('account.orders'),
                    data: $data
                );
            }

            if (!$actorId || (int) $business->owner_id !== $actorId) {
                FirebaseNotificationService::sendToBusiness(
                    business: $business,
                    title: 'Order Deleted',
                    message: "Order #{$orderRef} ({$customerName}) was deleted.",
                    redirectUrl: route('business.order.index'),
                    data: $data
                );
            }

            if ($orderDetails->assignedTo && $orderDetails->assignedTo->status === 'active') {
                $assignedId = (int) $orderDetails->assignedTo->id;
                if ($assignedId !== (int) $business->owner_id && (!$actorId || $assignedId !== $actorId)) {
                    FirebaseNotificationService::sendToUser(
                        user: $orderDetails->assignedTo,
                        title: 'Order Deleted',
                        message: "Order #{$orderRef} ({$customerName}) was deleted.",
                        redirectUrl: route('pos.order.index'),
                        data: $data
                    );
                }
            }
        } catch (\Throwable $e) {
            Log::error('Error sending order deleted notifications: ' . $e->getMessage(), [
                'order_id' => $order->id ?? null,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Send notifications when order_status changes.
     */
    private function notifyOrderStatusChanged(Order $order, Business $business, ?User $customerUser, ?int $actorId): void
    {
        $newStatus = strtolower((string) $order->order_status);
        $statusLabel = ucwords(str_replace('_', ' ', $newStatus));
        $orderRef = $order->invoice_number ?: (string) $order->id;
        $customerName = $order->customer_name ?: 'Customer';

        $data = [
            'type' => 'order_status_updated',
            'event_type' => $newStatus === 'canceled_by_user' ? 'order_cancelled_by_user' : 'order_status_updated',
            'order_id' => (string) $order->id,
            'business_id' => (string) $business->id,
            'invoice_number' => (string) $orderRef,
            'order_status' => $newStatus,
        ];

        // 1. Customer Notification
        if ($customerUser) {
            [$customerTitle, $customerMessage] = $this->getCustomerStatusCopy($order, $business, $newStatus, $orderRef, $statusLabel);

            FirebaseNotificationService::sendToUser(
                user: $customerUser,
                title: $customerTitle,
                message: $customerMessage,
                redirectUrl: route('account.order.details', $order->id),
                data: $data
            );
        }

        // 2. Business Owner Notification (skip if owner themselves performed this action)
        $isCancelledByUser = $newStatus === 'canceled_by_user';
        $businessTitle = $isCancelledByUser ? 'Order Cancelled by Customer' : 'Order Status Updated';
        $businessMessage = $isCancelledByUser
            ? "Order #{$orderRef} from {$customerName} was cancelled by the customer."
            : "Order #{$orderRef} ({$customerName}) status updated to {$statusLabel}.";

        if (!$actorId || (int) $business->owner_id !== $actorId) {
            FirebaseNotificationService::sendToBusiness(
                business: $business,
                title: $businessTitle,
                message: $businessMessage,
                redirectUrl: $this->getBusinessOrderUrl($business->id, $order->id),
                data: $data
            );
        }

        // 3. Eligible Staff Notifications (excluding owner and actor)
        $excludedUserIds = array_filter([
            (int) $business->owner_id,
            $actorId,
        ]);

        $staffRecipients = $this->getEligibleStaffRecipients($order, $excludedUserIds);
        foreach ($staffRecipients as $recipient) {
            FirebaseNotificationService::sendToUser(
                user: $recipient['user'],
                title: $businessTitle,
                message: $businessMessage,
                redirectUrl: $recipient['redirect_url'],
                data: $data
            );
        }

        // 4. Send two-sided WhatsApp status update alerts if enabled on this order record
        $this->sendOrderStatusWhatsappAlerts($order, $business, $customerUser);
    }

    /**
     * Send notifications when payment_status changes.
     */
    private function notifyPaymentStatusChanged(Order $order, Business $business, ?User $customerUser, ?int $actorId): void
    {
        $paymentStatus = strtolower((string) $order->payment_status);
        $orderRef = $order->invoice_number ?: (string) $order->id;
        $customerName = $order->customer_name ?: 'Customer';
        $formattedTotal = number_format((float) $order->total, 2);

        $data = [
            'type' => 'order_payment_updated',
            'event_type' => 'order_payment_updated',
            'order_id' => (string) $order->id,
            'business_id' => (string) $business->id,
            'invoice_number' => (string) $orderRef,
            'payment_status' => $paymentStatus,
        ];

        // 1. Customer Notification
        if ($customerUser) {
            [$custTitle, $custMessage] = match ($paymentStatus) {
                'paid' => ['Payment Confirmed', "Payment of ₹{$formattedTotal} for order #{$orderRef} has been confirmed."],
                'failed' => ['Payment Failed', "Payment for order #{$orderRef} failed or could not be verified."],
                'refunded' => ['Payment Refunded', "Payment of ₹{$formattedTotal} for order #{$orderRef} has been refunded."],
                default => ['Payment Status Updated', "Payment status for order #{$orderRef} is now " . ucfirst($paymentStatus) . "."],
            };

            FirebaseNotificationService::sendToUser(
                user: $customerUser,
                title: $custTitle,
                message: $custMessage,
                redirectUrl: route('account.order.details', $order->id),
                data: $data
            );
        }

        // 2. Business Owner Notification (skip if owner themselves made the change)
        [$bizTitle, $bizMessage] = match ($paymentStatus) {
            'paid' => ['Order Payment Received', "Payment of ₹{$formattedTotal} received for order #{$orderRef} ({$customerName})."],
            'failed' => ['Order Payment Failed', "Payment failed for order #{$orderRef} ({$customerName})."],
            'refunded' => ['Order Payment Refunded', "Order #{$orderRef} payment has been marked as refunded."],
            default => ['Order Payment Updated', "Payment status for order #{$orderRef} changed to " . ucfirst($paymentStatus) . "."],
        };

        if (!$actorId || (int) $business->owner_id !== $actorId) {
            FirebaseNotificationService::sendToBusiness(
                business: $business,
                title: $bizTitle,
                message: $bizMessage,
                redirectUrl: $this->getBusinessOrderUrl($business->id, $order->id),
                data: $data
            );
        }

        // 3. Eligible Staff Notifications (excluding owner and actor)
        $excludedUserIds = array_filter([
            (int) $business->owner_id,
            $actorId,
        ]);

        $staffRecipients = $this->getEligibleStaffRecipients($order, $excludedUserIds, includeTransactionStaff: true);
        foreach ($staffRecipients as $recipient) {
            FirebaseNotificationService::sendToUser(
                user: $recipient['user'],
                title: $bizTitle,
                message: $bizMessage,
                redirectUrl: $recipient['redirect_url'],
                data: $data
            );
        }
    }

    /**
     * Send notifications when customer submits manual UPI payment proof (pending verification).
     */
    private function notifyManualPaymentSubmitted(Order $order, Business $business, ?User $customerUser, ?int $actorId): void
    {
        $orderRef = $order->invoice_number ?: (string) $order->id;
        $customerName = $order->customer_name ?: 'Customer';
        $formattedTotal = number_format((float) $order->total, 2);

        $data = [
            'type' => 'order_payment_submitted',
            'event_type' => 'order_payment_submitted',
            'order_id' => (string) $order->id,
            'business_id' => (string) $business->id,
            'invoice_number' => (string) $orderRef,
            'payment_status' => 'pending',
        ];

        // 1. Customer Notification
        if ($customerUser) {
            FirebaseNotificationService::sendToUser(
                user: $customerUser,
                title: 'Payment Details Submitted',
                message: "Your payment details for order #{$orderRef} (₹{$formattedTotal}) have been submitted and are pending verification.",
                redirectUrl: route('account.order.details', $order->id),
                data: $data
            );
        }

        // 2. Business Owner Notification
        if (!$actorId || (int) $business->owner_id !== $actorId) {
            FirebaseNotificationService::sendToBusiness(
                business: $business,
                title: 'Payment Verification Pending',
                message: "{$customerName} submitted UPI payment details for order #{$orderRef} (₹{$formattedTotal}). Please verify.",
                redirectUrl: $this->getBusinessOrderUrl($business->id, $order->id),
                data: $data
            );
        }

        // 3. Eligible Staff Notifications (including transaction staff)
        $excludedUserIds = array_filter([
            (int) $business->owner_id,
            $actorId,
        ]);

        $staffRecipients = $this->getEligibleStaffRecipients($order, $excludedUserIds, includeTransactionStaff: true);
        foreach ($staffRecipients as $recipient) {
            FirebaseNotificationService::sendToUser(
                user: $recipient['user'],
                title: 'Payment Verification Pending',
                message: "{$customerName} submitted UPI payment details for order #{$orderRef} (₹{$formattedTotal}). Please verify.",
                redirectUrl: $recipient['transaction_url'] ?? $recipient['redirect_url'],
                data: $data
            );
        }
    }

    /**
     * Send notification when order is assigned to a staff member.
     */
    private function notifyOrderAssigned(Order $order, Business $business, ?int $actorId): void
    {
        $assignedUser = $order->assignedTo;
        if (!$assignedUser || $assignedUser->status !== 'active') {
            return;
        }

        $orderRef = $order->invoice_number ?: (string) $order->id;
        $customerName = $order->customer_name ?: 'Customer';
        $formattedTotal = number_format((float) $order->total, 2);

        $data = [
            'type' => 'order_assigned',
            'event_type' => 'order_assigned',
            'order_id' => (string) $order->id,
            'business_id' => (string) $business->id,
            'invoice_number' => (string) $orderRef,
            'assign_to' => (string) $assignedUser->id,
        ];

        $assignedId = (int) $assignedUser->id;

        if (!$actorId || $assignedId !== $actorId) {
            if ($assignedId === (int) $business->owner_id) {
                FirebaseNotificationService::sendToBusiness(
                    business: $business,
                    title: 'Order Assigned to You',
                    message: "Order #{$orderRef} ({$customerName}, ₹{$formattedTotal}) has been assigned to you.",
                    redirectUrl: $this->getBusinessOrderUrl($business->id, $order->id),
                    data: $data
                );
            } else {
                FirebaseNotificationService::sendToUser(
                    user: $assignedUser,
                    title: 'New Order Assigned',
                    message: "Order #{$orderRef} ({$customerName}, ₹{$formattedTotal}) has been assigned to you.",
                    redirectUrl: route('pos.order.index', ['order_id' => $order->id]),
                    data: $data
                );
            }
        }

        // Notify Business Owner if a staff member reassigned the order to someone else
        if ($assignedId !== (int) $business->owner_id && (!$actorId || (int) $business->owner_id !== $actorId)) {
            $assignedName = trim($assignedUser->first_name . ' ' . $assignedUser->last_name) ?: 'Staff';
            FirebaseNotificationService::sendToBusiness(
                business: $business,
                title: 'Order Assignment Updated',
                message: "Order #{$orderRef} has been assigned to {$assignedName}.",
                redirectUrl: $this->getBusinessOrderUrl($business->id, $order->id),
                data: $data
            );
        }
    }

    /**
     * Send notification when order total/items are updated without status/payment change.
     */
    private function notifyOrderTotalUpdated(Order $order, Business $business, ?User $customerUser, ?int $actorId): void
    {
        $orderRef = $order->invoice_number ?: (string) $order->id;
        $formattedTotal = number_format((float) $order->total, 2);

        $data = [
            'type' => 'order_updated',
            'event_type' => 'order_updated',
            'order_id' => (string) $order->id,
            'business_id' => (string) $business->id,
            'invoice_number' => (string) $orderRef,
        ];

        if ($customerUser) {
            FirebaseNotificationService::sendToUser(
                user: $customerUser,
                title: 'Order Updated',
                message: "Your order #{$orderRef} with {$business->name} has been updated. Updated total: ₹{$formattedTotal}.",
                redirectUrl: route('account.order.details', $order->id),
                data: $data
            );
        }

        if (!$actorId || (int) $business->owner_id !== $actorId) {
            FirebaseNotificationService::sendToBusiness(
                business: $business,
                title: 'Order Updated',
                message: "Order #{$orderRef} details updated. Total: ₹{$formattedTotal}.",
                redirectUrl: $this->getBusinessOrderUrl($business->id, $order->id),
                data: $data
            );
        }

        if ($order->assignedTo && $order->assignedTo->status === 'active') {
            $assignedId = (int) $order->assignedTo->id;
            if ($assignedId !== (int) $business->owner_id && (!$actorId || $assignedId !== $actorId)) {
                FirebaseNotificationService::sendToUser(
                    user: $order->assignedTo,
                    title: 'Order Updated',
                    message: "Order #{$orderRef} details updated. Total: ₹{$formattedTotal}.",
                    redirectUrl: route('pos.order.index', ['order_id' => $order->id]),
                    data: $data
                );
            }
        }
    }

    /**
     * Load order with required relationships using column projection.
     */
    private function loadOrderDetails(int $orderId): ?Order
    {
        return Order::query()
            ->select(
                'id',
                'business_id',
                'created_user_id',
                'assign_to',
                'customer_id',
                'business_customer_id',
                'transaction_id',
                'invoice_number',
                'order_source',
                'order_type',
                'customer_name',
                'customer_contact',
                'total',
                'payment_status',
                'order_status',
                'is_whatsapp_alert'
            )
            ->with([
                'business:id,owner_id,name,slug,contact',
                'business.owner:id,contact',
                'customer:id,first_name,last_name,email,contact,fcm_token,status',
                'businessCustomer:id,customer_id',
                'businessCustomer.customer:id,first_name,last_name,email,contact,fcm_token,status',
                'assignedTo:id,first_name,last_name,fcm_token,status',
            ])
            ->find($orderId);
    }

    /**
     * Resolve customer User model if linked directly or via BusinessCustomer.
     */
    private function resolveCustomerUser(Order $order): ?User
    {
        $customer = $order->customer ?: $order->businessCustomer?->customer;
        if (!$customer) {
            return null;
        }
        if (isset($customer->status) && $customer->status !== 'active') {
            return null;
        }
        return $customer;
    }

    /**
     * Resolve currently authenticated actor ID prioritizing the active panel guard.
     */
    private function resolveActorId(): ?int
    {
        try {
            if (request()->is('pos-manager*')) {
                return Auth::guard('pos')->id() ?? Auth::guard('web')->id();
            }
            return Auth::guard('web')->id() ?? Auth::guard('pos')->id();
        } catch (\Throwable $e) {
            return Auth::guard('web')->id() ?? Auth::guard('pos')->id();
        }
    }

    /**
     * Get eligible Business/POS staff recipients for order notifications (deduplicated).
     *
     * @return array<int, array{user: User, redirect_url: string, transaction_url: string|null}>
     */
    private function getEligibleStaffRecipients(Order $order, array $excludedUserIds = [], bool $includeTransactionStaff = false): array
    {
        $staffMembers = BusinessUser::query()
            ->select('id', 'business_id', 'user_id', 'role_id')
            ->with([
                'user:id,first_name,last_name,fcm_token,status',
                'role:id,permissions',
            ])
            ->where('business_id', $order->business_id)
            ->when(!empty($excludedUserIds), function ($query) use ($excludedUserIds) {
                $query->whereNotIn('user_id', $excludedUserIds);
            })
            ->get();

        $recipients = [];
        $orderStatus = strtolower((string) $order->order_status);

        foreach ($staffMembers as $member) {
            $user = $member->user;
            if (!$user || $user->status !== 'active') {
                continue;
            }

            if (isset($recipients[$user->id])) {
                continue;
            }

            $permissions = is_array($member->role?->permissions) ? $member->role->permissions : [];
            $hasPosAccess = !empty($permissions['pos_access']);
            $hasBusinessAccess = !empty($permissions['business_access']);
            $posPermissions = is_array($permissions['pos_permission'] ?? null) ? $permissions['pos_permission'] : [];

            $isAssigned = $order->assign_to && (int) $order->assign_to === (int) $user->id;
            $isCreator = $order->created_user_id && (int) $order->created_user_id === (int) $user->id;
            $canViewOrders = $hasPosAccess && !empty($posPermissions['view_orders']);
            $canViewAllOrders = $canViewOrders && !empty($posPermissions['view_all_orders']);
            $canHandleTransactions = $hasPosAccess && (!empty($posPermissions['edit_transactions']) || !empty($posPermissions['view_transactions']));

            $allowedOrderAccess = false;
            if ($isAssigned) {
                $allowedOrderAccess = true;
            } elseif ($hasBusinessAccess) {
                $allowedOrderAccess = true;
            } elseif ($canViewAllOrders || ($canViewOrders && $isCreator)) {
                $allowedOrderAccess = $this->roleAllowsOrderStatus($permissions, $posPermissions, $orderStatus);
            } elseif ($includeTransactionStaff && $canHandleTransactions) {
                $allowedOrderAccess = true;
            }

            if (!$allowedOrderAccess) {
                continue;
            }

            $redirectUrl = $hasPosAccess && ($canViewOrders || $isAssigned)
                ? route('pos.order.index', ['order_id' => $order->id])
                : ($hasBusinessAccess
                    ? $this->getBusinessOrderUrl($order->business_id, $order->id)
                    : route('pos.order.index', ['order_id' => $order->id]));

            $transactionUrl = $canHandleTransactions ? route('pos.transaction.index') : null;

            $recipients[$user->id] = [
                'user' => $user,
                'redirect_url' => $redirectUrl,
                'transaction_url' => $transactionUrl,
            ];
        }

        return array_values($recipients);
    }

    /**
     * Check if role's pos_order_statuses configuration allows the given order status.
     */
    private function roleAllowsOrderStatus(array $permissions, array $posPermissions, string $orderStatus): bool
    {
        $allowed = null;
        if (array_key_exists('pos_order_statuses', $posPermissions) || array_key_exists('order_statuses', $posPermissions)) {
            $allowed = $posPermissions['pos_order_statuses'] ?? $posPermissions['order_statuses'] ?? [];
        } elseif (array_key_exists('pos_order_statuses', $permissions)) {
            $allowed = $permissions['pos_order_statuses'] ?? [];
        }

        if ($allowed === null) {
            return true;
        }

        if (!is_array($allowed)) {
            return false;
        }

        $normalizedAllowed = array_map(fn($s) => strtolower((string) $s), $allowed);
        if (in_array('all', $normalizedAllowed, true)) {
            return true;
        }

        return in_array($orderStatus, $normalizedAllowed, true);
    }

    /**
     * Build customer title and message for a status transition.
     *
     * @return array{0: string, 1: string}
     */
    private function getCustomerStatusCopy(Order $order, Business $business, string $status, string $orderRef, string $statusLabel): array
    {
        $pickupOrDelivery = $order->order_type === 'pickup' ? 'Pickup' : 'Delivery';

        return match ($status) {
            'confirmed' => [
                'Order Confirmed',
                "Your order #{$orderRef} from {$business->name} has been confirmed.",
            ],
            'processing' => [
                'Order Processing',
                "Your order #{$orderRef} from {$business->name} is now being processed.",
            ],
            'ready_to_deliver' => [
                "Order Ready for {$pickupOrDelivery}",
                "Your order #{$orderRef} from {$business->name} is ready for " . strtolower($pickupOrDelivery) . ".",
            ],
            'delivered' => [
                'Order Delivered',
                "Your order #{$orderRef} from {$business->name} has been delivered. Thank you for shopping with us!",
            ],
            'canceled' => [
                'Order Cancelled',
                "Your order #{$orderRef} from {$business->name} has been cancelled by the store.",
            ],
            'canceled_by_user' => [
                'Order Cancelled',
                "Your order #{$orderRef} with {$business->name} has been cancelled.",
            ],
            default => [
                'Order Status Updated',
                "Your order #{$orderRef} from {$business->name} status is now {$statusLabel}.",
            ],
        };
    }

    /**
     * Resolve appropriate business/POS order URL based on business settings.
     */
    private function getBusinessOrderUrl(int $businessId, int $orderId): string
    {
        $setting = function_exists('getBusinessSettings') ? getBusinessSettings($businessId) : null;
        if ($setting && !$setting->is_ecommerce_system && $setting->is_pos_access) {
            return route('pos.order.index', ['order_id' => $orderId]);
        }
        return route('business.order.index', ['order_id' => $orderId]);
    }

    /**
     * Format order_source label cleanly.
     */
    private function formatOrderSource(?string $source): string
    {
        return match (strtolower((string) $source)) {
            'pos' => 'POS',
            'quotation' => 'Quotation',
            'web' => 'Web',
            default => 'Store',
        };
    }

    /**
     * Send both-side WhatsApp alerts on order creation, deducting one-time credit if enabled & sufficient.
     */
    private function sendOrderCreatedWhatsappAlerts(Order $order, Business $business, ?User $customerUser): bool
    {
        try {
            $businessSetting = BusinessSetting::query()
                ->select('id', 'business_id', 'order_whatsapp_alert', 'credit')
                ->where('business_id', $business->id)
                ->first();

            if (!$businessSetting || !$businessSetting->order_whatsapp_alert) {
                return false;
            }

            [$businessPhone, $customerPhone] = $this->resolveOrderWhatsappPhones($order, $business, $customerUser);
            if ($businessPhone === '' && $customerPhone === '') {
                return false;
            }

            $creditService = app(CreditService::class);
            $charge = $creditService->getOrderWhatsappAlertCharge();

            if ($charge > 0 && (float) $businessSetting->credit < $charge) {
                Log::warning('Order WhatsApp alert skipped: insufficient credit balance.', [
                    'business_id' => $business->id,
                    'order_id' => $order->id,
                    'required_credits' => $charge,
                    'available_credits' => (float) $businessSetting->credit,
                ]);
                return false;
            }

            $sent = $this->sendBothOrderWhatsappSides($order, $business, $businessPhone, $customerPhone, 'created');
            if ($sent && $charge > 0) {
                $creditService->deductOrderWhatsappAlertCharge($business->id, $order->id);
            }

            return $sent;
        } catch (\Throwable $e) {
            Log::error('Error sending order created WhatsApp alert: ' . $e->getMessage(), [
                'order_id' => $order->id ?? null,
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * Send both-side WhatsApp alerts on order status update using only orders.is_whatsapp_alert.
     */
    private function sendOrderStatusWhatsappAlerts(Order $order, Business $business, ?User $customerUser): void
    {
        try {
            if (!$order->is_whatsapp_alert) {
                return;
            }

            [$businessPhone, $customerPhone] = $this->resolveOrderWhatsappPhones($order, $business, $customerUser);
            if ($businessPhone === '' && $customerPhone === '') {
                return;
            }

            $this->sendBothOrderWhatsappSides($order, $business, $businessPhone, $customerPhone, 'status_updated');
        } catch (\Throwable $e) {
            Log::error('Error sending order status WhatsApp alert: ' . $e->getMessage(), [
                'order_id' => $order->id ?? null,
                'exception' => $e,
            ]);
        }
    }

    private function sendBothOrderWhatsappSides(
        Order $order,
        Business $business,
        string $businessPhone,
        string $customerPhone,
        string $event
    ): bool {
        $contentService = app(WhatsAppMessageContentService::class);
        $whatsAppService = app(WhatsAppService::class);

        $businessContent = $businessPhone !== ''
            ? $contentService->buildOrderBusinessAlert($order, $business, $event, $this->getBusinessOrderUrl($business->id, $order->id))
            : null;

        $customerContent = $customerPhone !== ''
            ? $contentService->buildOrderCustomerAlert($order, $business, $event, route('account.order.details', $order->id))
            : null;

        return $this->dispatchTwoSidedWhatsAppAlerts(
            $whatsAppService,
            $businessPhone,
            $businessContent,
            $customerPhone,
            $customerContent,
            [
                'business_id' => $business->id,
                'order_id' => $order->id,
                'event' => $event,
            ]
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveOrderWhatsappPhones(Order $order, Business $business, ?User $customerUser): array
    {
        $businessPhone = trim((string) ($business->contact ?: $business->owner?->contact ?: ''));
        $customerPhone = trim((string) (
            $order->customer_contact
            ?: $customerUser?->contact
            ?: $order->businessCustomer?->customer?->contact
            ?: ''
        ));

        return [$businessPhone, $customerPhone];
    }
}
