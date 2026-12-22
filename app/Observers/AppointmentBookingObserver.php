<?php

namespace App\Observers;

use Carbon\Carbon;
use App\Models\Business;
use App\Models\Expert;
use App\Mail\TokenCancelledMail;
use App\Mail\TokenComplitedMail;
use App\Models\AppointmentBooking;
use App\Mail\TokenConfirmationMail;
use Illuminate\Support\Facades\Mail;
use App\Mail\AppointmentCancelledMail;
use App\Mail\AppointmentComplitedMail;
use App\Mail\AppointmentConfirmationMail;
use App\Models\BusinessSetting;
use App\Services\CreditService;
use App\Services\FirebaseNotificationService;
use App\Services\WhatsAppMessageContentService;
use App\Services\WhatsAppService;
use App\Traits\SendsWhatsAppAlerts;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\TestStatus\Notice;

class AppointmentBookingObserver
{
    use SendsWhatsAppAlerts;
    /**
     * Handle the AppointmentBooking "created" event.
     */
    public function created(AppointmentBooking $appointmentBooking): void
    {
        $appointment_details = AppointmentBooking::query()
            ->select('id', 'token_number', 'business_id', 'expert_id', 'user_id', 'user_name', 'user_contact', 'slot_start_time', 'slot_end_time', 'booking_date', 'note', 'status', 'is_whatsapp_alert')
            ->with([
                'expert:id,user_id,slug,is_appointment_book_with_time_slot',
                'expert.user:id,first_name,last_name,email,fcm_token',
                'business:id,owner_id,name,slug,address,contact',
                'business.owner:id,contact',
                'user:id,first_name,email,contact,fcm_token'
            ])
            ->find($appointmentBooking->id);

        if ($appointment_details) {
            if ($appointment_details->user_id != null && $appointment_details->expert) {
                if ($appointment_details->expert->is_appointment_book_with_time_slot) {
                    if ($appointment_details->status == 'pending') {
                    } else if ($appointment_details->status == 'confirmed') {
                        // Mail::to($appointment_details->user->email)->send(new AppointmentConfirmationMail($appointment_details));
                    }
                } else {
                    if ($appointment_details->status == 'pending') {
                    } else if ($appointment_details->status == 'confirmed') {
                        // Mail::to($appointment_details->user->email)->send(new TokenConfirmationMail($appointment_details));
                    }
                }
            }

            // 1. Send push to Business Owner
            if ($appointment_details->business) {
                FirebaseNotificationService::sendToBusiness(
                    business: $appointment_details->business,
                    title: 'New Appointment Booking',
                    message: "Booking #{$appointment_details->token_number} received from {$appointment_details->user_name}",
                    redirectUrl: route('business.appointment.bookings.index'),
                    data: ['event_type' => 'appointment_booking', 'id' => (string) $appointment_details->id]
                );
            }

            // 2. Send push to Expert 
            if ($appointment_details->expert && $appointment_details->expert->user_id) {
                if (!$appointment_details->business || $appointment_details->expert->user_id != $appointment_details->business->owner_id) {
                    FirebaseNotificationService::sendToExpert(
                        expert: $appointment_details->expert,
                        title: 'New Appointment Booking',
                        message: "You have a new booking #{$appointment_details->token_number} with {$appointment_details->user_name}",
                        redirectUrl: route('expert.dashboard'),
                        data: ['event_type' => 'appointment_booking_expert', 'id' => (string) $appointment_details->id]
                    );
                }
            }

            // 3. Send push to Admins
            // FirebaseNotificationService::sendToAdmins(
            //     title: 'New System Booking',
            //     message: "Booking #{$appointment_details->token_number} created for {$appointment_details->business->name}",
            //     redirectUrl: route('admin.dashboard'),
            //     data: ['event_type' => 'appointment_booking', 'id' => (string) $appointment_details->id]
            // );

            // 4. Send push to Customer
            // if ($appointment_details->user) {
            //     FirebaseNotificationService::sendToUser(
            //         user: $appointment_details->user,
            //         title: 'Appointment Received',
            //         message: "Your booking #{$appointment_details->token_number} has been recorded.",
            //         redirectUrl: route('account.booking.details', $appointment_details->id),
            //         data: ['event_type' => 'appointment_booking', 'id' => (string) $appointment_details->id]
            //     );
            // }

            // 5. Send two-sided WhatsApp alerts (deducting credit once if enabled & sent)
            if ($this->sendAppointmentCreatedWhatsappAlerts($appointment_details)) {
                $appointmentBooking->forceFill(['is_whatsapp_alert' => true])->saveQuietly();
            }
        }

        // BusinessSetting::find($appointment_details->business_id)->decrement('credit', 1);
    }

    /**
     * Handle the AppointmentBooking "updated" event.
     */
    public function updated(AppointmentBooking $appointmentBooking): void
    {
        $insert = $appointmentBooking;
        $notification = '';

        //send mail
        if ($insert->wasChanged('status')) {
            $changes = $appointmentBooking->getChanges();
            if (in_array($changes['status'], ['pending', 'confirmed', 'in_progress', 'completed', 'cancel', 'cancel_by_user', 'auto_cancelled'])) {
                $appointment_details = AppointmentBooking::query()
                    ->select('id', 'token_number', 'business_id', 'expert_id', 'user_id', 'user_name', 'user_contact', 'slot_start_time', 'slot_end_time', 'booking_date', 'note', 'status', 'is_whatsapp_alert')
                    ->with([
                        'expert:id,user_id,slug,is_appointment_book_with_time_slot',
                        'expert.user:id,first_name,last_name,email,fcm_token',
                        'business:id,owner_id,name,slug,address,contact',
                        'business.owner:id,contact',
                        'user:id,first_name,email,contact,notification_token,fcm_token'
                    ])
                    ->find($insert->id);

                if ($appointment_details) {
                    $specialistName = $appointment_details->expert->user?->name ?? 'our specialist';
                    $hasTimeSlot = (bool) $appointment_details->expert?->is_appointment_book_with_time_slot;
                    $userEmail = $appointment_details->user?->email;

                    // 1. ACTION FROM USER SIDE -> Notify BUSINESS PANEL & EXPERT
                    if ($changes['status'] === 'cancel_by_user') {
                        if ($appointment_details->business) {
                            FirebaseNotificationService::sendToBusiness(
                                business: $appointment_details->business,
                                title: 'Booking Cancelled by Customer',
                                message: "Booking #{$appointment_details->token_number} for {$appointment_details->user_name} was cancelled by the customer.",
                                redirectUrl: route('business.appointment.bookings.index'),
                                data: [
                                    'event_type' => 'booking_cancelled_by_user',
                                    'id' => (string) $appointment_details->id,
                                    'token_number' => (string) $appointment_details->token_number,
                                ]
                            );
                        }

                        if ($appointment_details->expert && $appointment_details->expert->user_id) {
                            if (!$appointment_details->business || $appointment_details->expert->user_id != $appointment_details->business->owner_id) {
                                FirebaseNotificationService::sendToExpert(
                                    expert: $appointment_details->expert,
                                    title: 'Booking Cancelled by Customer',
                                    message: "Booking #{$appointment_details->token_number} for {$appointment_details->user_name} was cancelled by the customer.",
                                    redirectUrl: route('expert.dashboard'),
                                    data: [
                                        'event_type' => 'booking_cancelled_by_user',
                                        'id' => (string) $appointment_details->id,
                                        'token_number' => (string) $appointment_details->token_number,
                                    ]
                                );
                            }
                        }

                        // Send cancellation confirmation email to user
                        if (!empty($userEmail)) {
                            if ($hasTimeSlot) {
                                // Mail::to($userEmail)->send(new AppointmentCancelledMail($appointment_details));
                            } else {
                                // Mail::to($userEmail)->send(new TokenCancelledMail($appointment_details));
                            }
                        }
                    }

                    // 2. ACTIONS TAKEN FROM BUSINESS SIDE -> Notify USER
                    if ($appointment_details->user) {
                        if ($changes['status'] === 'confirmed') {
                            FirebaseNotificationService::sendToUser(
                                user: $appointment_details->user,
                                title: 'Appointment Confirmed',
                                message: "Your appointment with {$specialistName} has been confirmed.",
                                redirectUrl: route('account.booking.details', $appointment_details->id),
                                data: [
                                    'event_type' => 'appointment_confirmed',
                                    'id' => (string) $appointment_details->id,
                                ]
                            );

                            if (!empty($userEmail)) {
                                if ($hasTimeSlot) {
                                    // Mail::to($userEmail)->send(new AppointmentConfirmationMail($appointment_details));
                                } else {
                                    // Mail::to($userEmail)->send(new TokenConfirmationMail($appointment_details));
                                }
                            }
                        } elseif ($changes['status'] === 'completed') {
                            FirebaseNotificationService::sendToUser(
                                user: $appointment_details->user,
                                title: 'Appointment Completed',
                                message: "Your appointment with {$specialistName} has been completed.",
                                redirectUrl: route('account.booking.details', $appointment_details->id),
                                data: [
                                    'event_type' => 'appointment_completed',
                                    'id' => (string) $appointment_details->id,
                                ]
                            );

                            if (!empty($userEmail)) {
                                if ($hasTimeSlot) {
                                    // Mail::to($userEmail)->send(new AppointmentComplitedMail($appointment_details));
                                } else {
                                    // Mail::to($userEmail)->send(new TokenComplitedMail($appointment_details));
                                }
                            }
                        } elseif ($changes['status'] === 'cancel') {
                            FirebaseNotificationService::sendToUser(
                                user: $appointment_details->user,
                                title: 'Appointment Cancelled',
                                message: "Your appointment with {$specialistName} has been cancelled by the business.",
                                redirectUrl: route('account.booking.details', $appointment_details->id),
                                data: [
                                    'event_type' => 'appointment_cancelled_by_business',
                                    'id' => (string) $appointment_details->id,
                                ]
                            );

                            if (!empty($userEmail)) {
                                if ($hasTimeSlot) {
                                    // Mail::to($userEmail)->send(new AppointmentCancelledMail($appointment_details));
                                } else {
                                    // Mail::to($userEmail)->send(new TokenCancelledMail($appointment_details));
                                }
                            }
                        } elseif ($changes['status'] === 'in_progress') {
                            FirebaseNotificationService::sendToUser(
                                user: $appointment_details->user,
                                title: 'Your Turn Is Now',
                                message: "Your turn is now! Please proceed to meet {$specialistName} immediately.",
                                redirectUrl: route('account.booking.details', $appointment_details->id),
                                data: [
                                    'event_type' => 'appointment_in_progress',
                                    'id' => (string) $appointment_details->id,
                                ]
                            );
                        }
                    }

                    // 3. Notify next user in line if status changed to in_progress
                    if ($changes['status'] === 'in_progress' && $appointment_details->expert) {
                        $expert = Expert::select('id', 'is_appointment_book_with_time_slot')
                            ->find($appointment_details->expert->id);

                        if ($expert) {
                            $nextBookingQuery = AppointmentBooking::select(
                                'id',
                                'token_number',
                                'business_id',
                                'expert_id',
                                'user_id',
                                'user_name',
                                'user_contact',
                                'slot_start_time',
                                'slot_end_time',
                                'booking_date',
                                'note',
                                'status'
                            )
                                ->with([
                                    'expert:id,user_id,slug,is_appointment_book_with_time_slot',
                                    'expert.user:id,first_name,last_name',
                                    'business:id,owner_id,name,slug,address',
                                    'user:id,first_name,email,notification_token,fcm_token',
                                ])
                                ->whereDate('booking_date', Carbon::today())
                                ->where('expert_id', $expert->id)
                                ->where('status', 'confirmed')
                                ->where('id', '!=', $insert->id);

                            $orderByField = $expert->is_appointment_book_with_time_slot ? 'slot_start_time' : 'token_number';
                            $nextBooking = $nextBookingQuery->orderBy($orderByField)->first();

                            if ($nextBooking && $nextBooking->user) {
                                FirebaseNotificationService::sendToUser(
                                    user: $nextBooking->user,
                                    title: 'Hello ' . $nextBooking->user->first_name,
                                    message: 'Just a heads-up! You’re next for your appointment with ' . ($nextBooking->expert->user?->name ?? 'our specialist'),
                                    redirectUrl: route('account.booking.details', $nextBooking->id),
                                    data: [
                                        'event_type' => 'appointment_turn',
                                        'id' => (string) $nextBooking->id,
                                    ]
                                );
                            }
                        }
                    }

                    // 4. Send two-sided WhatsApp status update alerts if enabled on this appointment record
                    $this->sendAppointmentStatusWhatsappAlerts($appointment_details);
                }
            }
        }
    }

    /**
     * Handle the AppointmentBooking "deleted" event.
     */
    public function deleted(AppointmentBooking $appointmentBooking): void
    {
        //
    }

    /**
     * Handle the AppointmentBooking "restored" event.
     */
    public function restored(AppointmentBooking $appointmentBooking): void
    {
        //
    }

    /**
     * Handle the AppointmentBooking "force deleted" event.
     */
    public function forceDeleted(AppointmentBooking $appointmentBooking): void
    {
        //
    }

    /**
     * Send both-side WhatsApp alerts on appointment creation, deducting one-time credit if enabled & sufficient.
     */
    private function sendAppointmentCreatedWhatsappAlerts(AppointmentBooking $appointment): bool
    {
        try {
            if (!$appointment->business) {
                return false;
            }

            $businessSetting = BusinessSetting::query()
                ->select('id', 'business_id', 'appointment_whatsapp_alert', 'credit')
                ->where('business_id', $appointment->business_id)
                ->first();

            if (!$businessSetting || !$businessSetting->appointment_whatsapp_alert) {
                return false;
            }

            [$businessPhone, $customerPhone] = $this->resolveAppointmentWhatsappPhones($appointment);
            if ($businessPhone === '' && $customerPhone === '') {
                return false;
            }

            $creditService = app(CreditService::class);
            $charge = $creditService->getAppointmentWhatsappAlertCharge();

            if ($charge > 0 && (float) $businessSetting->credit < $charge) {
                Log::warning('Appointment WhatsApp alert skipped: insufficient credit balance.', [
                    'business_id' => $appointment->business_id,
                    'appointment_id' => $appointment->id,
                    'required_credits' => $charge,
                    'available_credits' => (float) $businessSetting->credit,
                ]);
                return false;
            }

            $sent = $this->sendBothAppointmentWhatsappSides($appointment, $businessPhone, $customerPhone, 'created');
            if ($sent && $charge > 0) {
                $creditService->deductAppointmentWhatsappAlertCharge($appointment->business_id, $appointment->id);
            }

            return $sent;
        } catch (\Throwable $e) {
            Log::error('Error sending appointment created WhatsApp alert: ' . $e->getMessage(), [
                'appointment_id' => $appointment->id ?? null,
                'exception' => $e,
            ]);

            return false;
        }
    }

    /**
     * Send both-side WhatsApp alerts on appointment status update using only appointment_bookings.is_whatsapp_alert.
     */
    private function sendAppointmentStatusWhatsappAlerts(AppointmentBooking $appointment): void
    {
        try {
            if (!$appointment->is_whatsapp_alert || !$appointment->business) {
                return;
            }

            [$businessPhone, $customerPhone] = $this->resolveAppointmentWhatsappPhones($appointment);
            if ($businessPhone === '' && $customerPhone === '') {
                return;
            }

            $this->sendBothAppointmentWhatsappSides($appointment, $businessPhone, $customerPhone, 'status_updated');
        } catch (\Throwable $e) {
            Log::error('Error sending appointment status WhatsApp alert: ' . $e->getMessage(), [
                'appointment_id' => $appointment->id ?? null,
                'exception' => $e,
            ]);
        }
    }

    private function sendBothAppointmentWhatsappSides(
        AppointmentBooking $appointment,
        string $businessPhone,
        string $customerPhone,
        string $event
    ): bool {
        $contentService = app(WhatsAppMessageContentService::class);
        $whatsAppService = app(WhatsAppService::class);
        $business = $appointment->business;

        $businessContent = $businessPhone !== ''
            ? $contentService->buildAppointmentBusinessAlert(
                $appointment,
                $business,
                $event,
                route('business.appointment.bookings.index')
            )
            : null;

        $customerContent = $customerPhone !== ''
            ? $contentService->buildAppointmentCustomerAlert(
                $appointment,
                $business,
                $event,
                route('account.booking.details', $appointment->id)
            )
            : null;

        return $this->dispatchTwoSidedWhatsAppAlerts(
            $whatsAppService,
            $businessPhone,
            $businessContent,
            $customerPhone,
            $customerContent,
            [
                'business_id' => $business->id,
                'appointment_id' => $appointment->id,
                'event' => $event,
            ]
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveAppointmentWhatsappPhones(AppointmentBooking $appointment): array
    {
        $businessPhone = trim((string) ($appointment->business?->contact ?: $appointment->business?->owner?->contact ?: ''));
        $customerPhone = trim((string) ($appointment->user_contact ?: $appointment->user?->contact ?: ''));

        return [$businessPhone, $customerPhone];
    }
}
