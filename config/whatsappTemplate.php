<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Meta WhatsApp Cloud API Templates
    |--------------------------------------------------------------------------
    |
    | Centralized constant definitions for approved Meta WhatsApp templates
    | and their configured language codes. Do not read templates from .env.
    |
    */

    'otp' => [
        'name' => 'hereits_otp',
        'language' => 'en_us',
        'button_type' => 'url',
    ],

    'inquiry_alert' => [
        'name' => 'hereits_inquiry_alert',
        'language' => 'en_in',
        'button_type' => 'url',
        'button_text' => 'Manage Inquiry',
    ],

    'order_business_alert' => [
        'name' => 'hereits_order_business_alert',
        'language' => 'en_in',
        'button_type' => 'url',
        'button_text' => 'View Order',
    ],

    'order_customer_alert' => [
        'name' => 'hereits_order_customer_alert',
        'language' => 'en_in',
        'button_type' => 'url',
        'button_text' => 'View Order',
    ],

    'appointment_business_alert' => [
        'name' => 'hereits_appointment_business_alert',
        'language' => 'en_in',
        'button_type' => 'url',
        'button_text' => 'View Booking',
    ],

    'appointment_customer_alert' => [
        'name' => 'hereits_appointment_customer_alert',
        'language' => 'en_in',
        'button_type' => 'url',
        'button_text' => 'View Booking',
    ],
];
