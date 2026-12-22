<?php

return [
    'email_preview' => env('MEETING_EMAIL_PREVIEW', false),
    'email_reminders' => env('MEETING_EMAIL_REMINDERS', true),
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),
    'max_participants' => (int) env('MEETING_MAX_PARTICIPANTS', 12),
    'max_minutes' => (int) env('MEETING_MAX_MINUTES', 60),
    'token_ttl' => 60,
    // Per-IP ceilings. Everyone behind one office or school NAT shares them, and each person in a call
    // polls meeting status every 5 s (guests waiting for admission every 3 s), so size them for full rooms.
    'api_ip_per_minute' => (int) env('MEETING_API_IP_PER_MINUTE', 3000),
    'join_ip_per_minute' => (int) env('MEETING_JOIN_IP_PER_MINUTE', 3000),
    'livekit_url' => env('LIVEKIT_URL', 'ws://localhost:7880'),
    'livekit_http_url' => env('LIVEKIT_HTTP_URL', 'http://localhost:7880'),
    'livekit_key' => env('LIVEKIT_API_KEY'),
    'livekit_secret' => env('LIVEKIT_API_SECRET'),
    'firebase_credentials' => env('FIREBASE_CREDENTIALS'),
    'firebase_project' => env('FIREBASE_PROJECT_ID'),
    'firebase_web_api_key' => env('FIREBASE_WEB_API_KEY'),
    'firebase_local_token_lookup' => env('FIREBASE_LOCAL_TOKEN_LOOKUP', false),
    'firebase_web_lookup' => env('FIREBASE_WEB_LOOKUP', false),
    // The OAuth web client in the Firebase project. The secret is only needed for the app's sign-in.
    'google_client_id' => env('GOOGLE_CLIENT_ID'),
    'google_client_secret' => env('GOOGLE_CLIENT_SECRET'),
    // Return addresses the app may ask to come back to: its own scheme, and Expo Go during development.
    'google_app_redirects' => array_map('trim', explode(',', (string) env('GOOGLE_APP_REDIRECTS', 'joinmeeting://,exp://'))),
];
