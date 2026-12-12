@if(config('services.firebase.api_key') && config('services.firebase.project_id'))
<link rel="stylesheet" href="{{ asset('assets/common/css/firebase-notification.css') }}?v={{ file_exists(public_path('assets/common/css/firebase-notification.css')) ? filemtime(public_path('assets/common/css/firebase-notification.css')) : time() }}">
<script data-cfasync="false">
    window.firebaseConfig = {
        apiKey: "{{ config('services.firebase.api_key') }}",
        authDomain: "{{ config('services.firebase.auth_domain') }}",
        projectId: "{{ config('services.firebase.project_id') }}",
        storageBucket: "{{ config('services.firebase.storage_bucket') }}",
        messagingSenderId: "{{ config('services.firebase.messaging_sender_id') }}",
        appId: "{{ config('services.firebase.app_id') }}",
        vapidKey: "{{ config('services.firebase.vapid_key') }}",
        isAuthenticated: {{ auth()->check() || auth('pos')->check() || auth('expert')->check() || auth('admin')->check() ? 'true' : 'false' }},
        authId: "{{ auth()->id() ?? (auth('pos')->id() ?? (auth('expert')->user()?->user_id ?? (auth('admin')->id() ?? ''))) }}",
        csrfToken: "{{ csrf_token() }}"
    };
</script>
<script type="module" crossorigin="anonymous" data-cfasync="false" src="{{ asset('assets/common/js/firebase-notification.js') }}?v={{ file_exists(public_path('assets/common/js/firebase-notification.js')) ? filemtime(public_path('assets/common/js/firebase-notification.js')) : time() }}"></script>
@endif
