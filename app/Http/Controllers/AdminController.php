<?php

namespace App\Http\Controllers;

use App\Models\Meeting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    public function meetings(Request $request): JsonResponse
    {
        $query = Meeting::with('host:id,name,email,username')
            ->withCount(['participants', 'admissions', 'bookings']);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $meetings = $query->latest('created_at')->limit(100)->get();

        return response()->json([
            'meetings' => $meetings->map(fn (Meeting $m) => [
                'meeting_code' => $m->meeting_code,
                'title' => $m->title,
                'status' => $m->status,
                'access_mode' => $m->access_mode,
                'locked' => $m->locked,
                'max_participants' => $m->max_participants,
                'host' => $m->host?->only(['id', 'name', 'email', 'username']),
                'scheduled_at' => $m->scheduled_at,
                'started_at' => $m->started_at,
                'ended_at' => $m->ended_at,
                'expires_at' => $m->expires_at,
                'created_at' => $m->created_at,
                'participants_count' => $m->participants_count,
                'admissions_count' => $m->admissions_count,
                'bookings_count' => $m->bookings_count,
            ]),
        ]);
    }

    public function records(Request $request, Meeting $meeting): JsonResponse
    {
        $meeting->load(['host:id,name,email,username', 'participants', 'admissions', 'events', 'bookings.user:id,name,email']);

        return response()->json([
            'meeting' => [
                'meeting_code' => $meeting->meeting_code,
                'title' => $meeting->title,
                'status' => $meeting->status,
                'access_mode' => $meeting->access_mode,
                'locked' => $meeting->locked,
                'max_participants' => $meeting->max_participants,
                'timezone' => $meeting->timezone,
                'duration_minutes' => $meeting->duration_minutes,
                'host' => $meeting->host?->only(['id', 'name', 'email', 'username']),
                'scheduled_at' => $meeting->scheduled_at,
                'started_at' => $meeting->started_at,
                'ended_at' => $meeting->ended_at,
                'expires_at' => $meeting->expires_at,
                'created_at' => $meeting->created_at,
            ],
            'participants' => $meeting->participants->map(fn ($p) => [
                'id' => $p->id,
                'display_name' => $p->display_name,
                'role' => $p->role,
                'joined_at' => $p->joined_at,
                'left_at' => $p->left_at,
                'removed_at' => $p->removed_at,
            ]),
            'admissions' => $meeting->admissions->map(fn ($a) => [
                'id' => $a->id,
                'display_name' => $a->display_name,
                'status' => $a->status,
                'created_at' => $a->created_at,
            ]),
            'bookings' => $meeting->bookings->map(fn ($b) => [
                'id' => $b->id,
                'user' => $b->user?->only(['id', 'name', 'email']),
                'timezone' => $b->timezone,
                'cancelled_at' => $b->cancelled_at,
                'created_at' => $b->created_at,
            ]),
            'events' => $meeting->events->map(fn ($e) => [
                'id' => $e->id,
                'event_type' => $e->event_type,
                'payload' => $e->payload,
                'created_at' => $e->created_at,
            ]),
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        $users = User::withCount('meetings')
            ->latest('id')
            ->limit(200)
            ->get(['id', 'name', 'username', 'email', 'status', 'is_admin', 'created_at']);

        return response()->json([
            'users' => $users->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'username' => $u->username,
                'email' => $u->email,
                'status' => $u->status,
                'is_admin' => $u->is_admin,
                'meetings_count' => $u->meetings_count,
                'created_at' => $u->created_at,
            ]),
        ]);
    }
}
