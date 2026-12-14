@extends('business.layouts.main')
@section('title', 'WhatsApp Alert Settings')

@push('style')
<style>
    .whatsapp-alert-hero {
        border-radius: 16px;
        border: 1px solid #d1fae5;
        background: linear-gradient(135deg, #ecfdf5 0%, #f0fdf4 100%);
    }

    .whatsapp-alert-hero-icon {
        width: 46px;
        height: 46px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        font-size: 1.35rem;
        background-color: #16a34a;
        color: #fff;
    }

    .whatsapp-alert-card {
        border-radius: 16px;
        border: 1.5px solid #e9ecef;
        background: #fff;
        transition: all 0.25s ease;
    }

    .whatsapp-alert-card:hover {
        border-color: #86efac;
        box-shadow: 0 6px 18px rgba(22, 163, 74, 0.08);
        transform: translateY(-2px);
    }

    .whatsapp-alert-icon {
        width: 44px;
        height: 44px;
        border-radius: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.25rem;
        flex-shrink: 0;
    }

    .whatsapp-price-pill {
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
        font-size: 0.78rem;
        font-weight: 700;
        padding: 0.35rem 0.75rem;
        border-radius: 999px;
        background-color: #f0fdf4;
        color: #15803d;
        border: 1px solid #bbf7d0;
    }

    .whatsapp-info-box {
        background-color: #f8fafc;
        border-radius: 12px;
        border: 1px solid #e2e8f0;
        padding: 0.75rem 0.9rem;
        font-size: 0.8rem;
        color: #475569;
        line-height: 1.45;
    }

    .whatsapp-alert-card .form-check.form-switch {
        padding-left: 0;
        margin: 0;
        display: inline-flex;
        align-items: center;
        justify-content: flex-end;
        flex-shrink: 0;
    }

    .whatsapp-alert-card .form-check-input.whatsapp-switch {
        width: 2.9rem;
        height: 1.5rem;
        cursor: pointer;
        margin: 0;
        float: none;
        background-color: #cbd5e1;
        border-color: #94a3b8;
        transition: background-color 0.2s ease, border-color 0.2s ease;
    }

    .whatsapp-alert-card .form-check-input.whatsapp-switch:checked {
        background-color: #16a34a;
        border-color: #16a34a;
    }

    [data-theme="dark"] .whatsapp-alert-hero {
        background: rgba(22, 163, 74, 0.12);
        border-color: rgba(34, 197, 94, 0.3);
    }

    [data-theme="dark"] .whatsapp-alert-card {
        background-color: var(--bg-card, #2d2d2d);
        border-color: var(--border-color, #444);
        color: var(--text-color, #e0e0e0);
    }

    [data-theme="dark"] .whatsapp-info-box {
        background-color: rgba(255, 255, 255, 0.04);
        border-color: var(--border-color, #444);
        color: #cbd5e1;
    }

    [data-theme="dark"] .whatsapp-price-pill {
        background-color: rgba(22, 163, 74, 0.18);
        border-color: rgba(34, 197, 94, 0.35);
        color: #86efac;
    }
</style>
@endpush

@section('content')
@php
    $orderCharge = (float) ($siteSetting->whatsapp_message_charge_for_per_order ?? 0);
    $appointmentCharge = (float) ($siteSetting->whatsapp_message_charge_for_per_appointment ?? 0);
    $inquiryCharge = (float) ($siteSetting->whatsapp_message_charge_for_per_inquiry ?? 0);

    $alertItems = [
        [
            'field' => 'order_whatsapp_alert',
            'title' => 'Order WhatsApp Alert',
            'badge' => 'Orders',
            'badge_class' => 'bg-success bg-opacity-10 text-success',
            'icon' => 'bi-bag-check-fill',
            'icon_class' => 'bg-success bg-opacity-10 text-success',
            'charge' => $orderCharge,
            'summary' => 'Send instant WhatsApp notifications when orders are placed or their status changes.',
            'info' => 'Covers new website/POS order confirmations, status updates (confirmed, processing, ready, delivered, cancelled), and order alerts.',
            'checked' => !empty($setting->order_whatsapp_alert),
        ],
        [
            'field' => 'appointment_whatsapp_alert',
            'title' => 'Appointment WhatsApp Alert',
            'badge' => 'Appointments',
            'badge_class' => 'bg-primary bg-opacity-10 text-primary',
            'icon' => 'bi-calendar2-check-fill',
            'icon_class' => 'bg-primary bg-opacity-10 text-primary',
            'charge' => $appointmentCharge,
            'summary' => 'Send automated WhatsApp updates for appointment bookings and queue progress.',
            'info' => 'Covers booking confirmations, turn/in-progress reminders, completed notifications, and cancellation alerts.',
            'checked' => !empty($setting->appointment_whatsapp_alert),
        ],
        [
            'field' => 'inquiry_whatsapp_alert',
            'title' => 'Inquiry WhatsApp Alert',
            'badge' => 'Inquiries',
            'badge_class' => 'bg-info bg-opacity-10 text-info',
            'icon' => 'bi-chat-dots-fill',
            'icon_class' => 'bg-info bg-opacity-10 text-info',
            'charge' => $inquiryCharge,
            'summary' => 'Receive and send real-time WhatsApp alerts for storefront customer inquiries.',
            'info' => 'Covers product, service, and contact inquiries submitted from your store profile and catalog.',
            'checked' => !empty($setting->inquiry_whatsapp_alert),
        ],
    ];
@endphp

<div class="d-flex justify-content-between flex-wrap flex-md-nowrap align-items-center pt-3 pb-2 mb-4 border-bottom gap-2">
    <div>
        <h1 class="h2 mb-0 fw-bold">WhatsApp Alert</h1>
        <p class="text-muted small mb-0 mt-1">Manage automated WhatsApp alerts, per-message charges, and preferences.</p>
    </div>
    <nav aria-label="breadcrumb">
        <ol class="breadcrumb mb-0">
            <li class="breadcrumb-item"><a href="{{ route('business.dashboard') }}" class="text-decoration-none">Home</a></li>
            <li class="breadcrumb-item">Settings</li>
            <li class="breadcrumb-item active" aria-current="page">WhatsApp Alert</li>
        </ol>
    </nav>
</div>

<div class="whatsapp-alert-hero p-3 p-md-4 mb-4 shadow-sm">
    <div class="d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
        <div class="d-flex align-items-start gap-3">
            <div class="whatsapp-alert-hero-icon">
                <i class="bi bi-whatsapp"></i>
            </div>
            <div>
                <h5 class="fw-bold mb-1 text-dark">Automated WhatsApp Notifications</h5>
                <p class="text-muted small mb-0">
                    Enable WhatsApp alerts per module below. Credit charges shown are deducted per WhatsApp message sent from your business credit wallet.
                </p>
            </div>
        </div>
        <div class="text-md-end flex-shrink-0">
            <span class="badge bg-white text-dark border rounded-pill px-3 py-2 shadow-sm">
                <i class="bi bi-wallet2 text-success me-1"></i>
                Wallet Balance: <strong>{{ number_format((float) ($setting->credit ?? 0), 2) }} Credits</strong>
            </span>
        </div>
    </div>
</div>

<form action="{{ route('business.setting.business.whatsapp_alert.update') }}" data-action="reload" class="formaction" method="POST">
    @csrf

    <div class="row g-4 mb-4">
        @foreach($alertItems as $item)
        <div class="col-lg-4 col-md-6">
            <div class="whatsapp-alert-card h-100 d-flex flex-column">
                <div class="card-body p-4 d-flex flex-column gap-3 h-100">
                    <div class="d-flex align-items-start justify-content-between gap-3">
                        <div class="d-flex align-items-center gap-3">
                            <div class="whatsapp-alert-icon {{ $item['icon_class'] }}">
                                <i class="bi {{ $item['icon'] }}"></i>
                            </div>
                            <div>
                                <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                                    <h6 class="fw-bold mb-0">{{ $item['title'] }}</h6>
                                    <span class="badge {{ $item['badge_class'] }} rounded-pill">{{ $item['badge'] }}</span>
                                </div>
                                <p class="text-muted small mb-0">{{ $item['summary'] }}</p>
                            </div>
                        </div>

                        <div class="form-check form-switch">
                            <input
                                class="form-check-input whatsapp-switch"
                                type="checkbox"
                                role="switch"
                                name="{{ $item['field'] }}"
                                id="{{ $item['field'] }}"
                                value="1"
                                {{ $item['checked'] ? 'checked' : '' }}>
                        </div>
                    </div>

                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 pt-2 border-top">
                        <span class="text-muted small fw-semibold">Message Charge</span>
                        <span class="whatsapp-price-pill">
                            <i class="bi bi-tag-fill"></i>
                            @if($item['charge'] > 0)
                                {{ number_format($item['charge'], 2) }} Credits / msg
                            @else
                                Free (0.00 Credits / msg)
                            @endif
                        </span>
                    </div>

                    <div class="whatsapp-info-box mt-auto">
                        <i class="bi bi-info-circle text-success me-1"></i>
                        {{ $item['info'] }}
                    </div>
                </div>
            </div>
        </div>
        @endforeach
    </div>

    <div class="d-flex justify-content-end mb-4">
        <button class="btn btn-primary px-5 py-2 rounded-pill fw-bold shadow-sm btn_action w-100 w-sm-auto" type="submit">
            <span id="loader" class="spinner-border spinner-border-sm d-none me-1" role="status" aria-hidden="true"></span>
            <i class="bi bi-save me-1" id="buttonIcon"></i>
            <span id="buttonText">Save WhatsApp Alerts</span>
        </button>
    </div>
</form>
@endsection
