<?php

namespace App\Http\Controllers\Guest;

use App\Http\Controllers\Controller;
use App\Models\Albums;
use App\Models\Ceramonies;
use App\Models\GuestList;
use App\Models\HostFamilyDetails;
use App\Models\Pictures;
use App\Models\Videos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class GuestInvitationController extends Controller
{
    public function showLogin()
    {
        return view('guest.login');
    }

    public function login(Request $request)
    {
        $request->validate([
            'phone' => 'required', // This field handles both input types now
            'password' => 'required',
        ]);

        $input = $request->phone;

        // 1. Dynamic Lookup: Check both the phone number AND email columns
        $guest = GuestList::where(function ($query) use ($input) {
            $query->where('guest_number', $input)
                ->orWhere('guest_email', $input);
        })->first();

        // 2. Validate Credentials
        if (!$guest || !Hash::check($request->password, $guest->password)) {
            return back()->with('error', 'Check your credentials.');
        }

        // 3. Store the precise database key in the session instead of raw input
        session(['guest_phone' => $guest->guest_number]);

        return redirect()->route('guest.select');
    }

    public function selectWedding()
    {
        $phone = session('guest_phone');

        if (!$phone) {
            return redirect()->route('guest.login');
        }

        // Check if any invitations are valid
        $invitations = GuestList::where('guest_number', $phone)
            ->with('host')
            ->get();
            
        // Filter out expired hosts
        $invitations = $invitations->filter(function($invite) {
            if ($invite->host && $invite->host->package_expires_at) {
                return \Carbon\Carbon::parse($invite->host->package_expires_at)->endOfDay()->isFuture();
            }
            return true;
        });

        $calendarEvents = [];
        foreach ($invitations as $invite) {
            $assignedNames = explode(', ', $invite->assigned_ceremonies);
            $ceremonies = \App\Models\Ceramonies::where('host_id', $invite->host_id)
                ->whereIn('ceramony_name', $assignedNames)
                ->get();
            
            foreach($ceremonies as $ceremony) {
                // Determine color based on invitation status
                $color = '#d63384'; // Default Pink (New/Pending)
                if ($invite->status === 'accepted') $color = '#4CAF50'; // Green
                if ($invite->status === 'declined' || $invite->status === 'rejected') $color = '#F44336'; // Red

                $calendarEvents[] = [
                    'title' => $ceremony->ceramony_name . ' (' . ($invite->host->bride_name ?? '') . ' & ' . ($invite->host->groom_name ?? '') . ')',
                    'start' => $ceremony->ceramony_date . 'T' . $ceremony->ceramony_time,
                    'url' => route('guest.wedding.details', $invite->uuid),
                    'color' => $color
                ];
            }
        }

        return view('guest.selection', compact('invitations', 'calendarEvents'));
    }

    public function updateStatus(Request $request, $uuid)
    {
        $column = \Illuminate\Support\Str::isUuid($uuid) ? 'uuid' : 'id';
        $invite = GuestList::where($column, $uuid)->where('guest_number', session('guest_phone'))->firstOrFail();
        
        $assignedNames = explode(', ', $invite->assigned_ceremonies);
        $statuses = [];
        foreach ($assignedNames as $name) {
            $statuses[$name] = $request->status; // 'accepted' or 'declined'
        }

        $invite->update([
            'status' => $request->status,
            'ceremony_status' => $statuses
        ]);

        if ($request->status == 'accepted') {
            return redirect()->route('guest.wedding.details', $uuid);
        }
        return redirect()->route('guest.select')->with('info', 'invitation declined');
    }

    public function updateCeremonyStatus(Request $request, $uuid)
    {
        $column = \Illuminate\Support\Str::isUuid($uuid) ? 'uuid' : 'id';
        $invite = GuestList::where($column, $uuid)->where('guest_number', session('guest_phone'))->firstOrFail();
        
        $statuses = $invite->ceremony_status ?? [];
        $statuses[$request->ceremony_name] = $request->status;
        
        $invite->ceremony_status = $statuses;
        
        // Determine global status
        $allAccepted = true;
        $allDeclined = true;
        $assignedNames = explode(', ', $invite->assigned_ceremonies);
        foreach ($assignedNames as $name) {
            $status = $statuses[$name] ?? 'pending';
            if ($status !== 'accepted') $allAccepted = false;
            if ($status !== 'rejected' && $status !== 'declined') $allDeclined = false;
        }

        if ($allAccepted) {
            $invite->status = 'accepted';
        } elseif ($allDeclined) {
            $invite->status = 'declined';
        } else {
            $invite->status = 'partially_accepted'; // At least one ceremony accepted/pending
        }

        $invite->save();

        return redirect()->back()->with('success', 'RSVP updated for ' . $request->ceremony_name);
    }

    public function saveTheDate($uuid)
    {
        // Allow access directly via link without needing to be logged in first
        $column = \Illuminate\Support\Str::isUuid($uuid) ? 'uuid' : 'id';
        $invite = GuestList::where($column, $uuid)->with('host')->firstOrFail();

        if ($invite->host && $invite->host->package_expires_at && \Carbon\Carbon::parse($invite->host->package_expires_at)->endOfDay()->isPast()) {
            return abort(403, 'This wedding invitation is no longer active.');
        }

        // Auto-login the guest for this session so they can navigate the dashboard later
        if (!session()->has('guest_phone')) {
            session(['guest_phone' => $invite->guest_number]);
        }
        
        $saveDateData = \App\Models\SaveDate::where('host_id', $invite->host_id)->latest()->first();
        $invitation = \App\Models\Invitation::where('host_id', $invite->host_id)->latest()->first();
        $ceremony = \App\Models\Ceramonies::where('host_id', $invite->host_id)->latest()->first();
        
        // Prioritize the actual Invitation's wedding date over an arbitrary ceremony date
        $weddingDate = $invitation->wedding_date ?? $ceremony->ceramony_date ?? null;

        // Render selected Save The Date HTML template if available
        $selectedTemplate = ($saveDateData && !empty($saveDateData->template)) 
            ? $saveDateData->template 
            : 'savethedate/invitation.html';

        $renderedHtml = \App\Services\SaveDateTemplateService::render($selectedTemplate, $invitation, $saveDateData, $invite);
        if ($renderedHtml) {
            return response($renderedHtml, 200)->header('Content-Type', 'text/html');
        }

        return view('guest.save_the_date', compact('invite', 'saveDateData', 'weddingDate', 'invitation'));
    }

    public function showCeremonies($uuid)
    {
        $phone = session('guest_phone');
        $column = \Illuminate\Support\Str::isUuid($uuid) ? 'uuid' : 'id';
        $invite = GuestList::where($column, $uuid)->where('guest_number', $phone)->with('host')->firstOrFail();

        if ($invite->host && $invite->host->package_expires_at && \Carbon\Carbon::parse($invite->host->package_expires_at)->endOfDay()->isPast()) {
            return abort(403, 'This wedding invitation is no longer active.');
        }

        $guest = $invite;
        $hostId = $invite->host_id;

        // Fetch Invitation
        $invitation = \App\Models\Invitation::where('host_id', $hostId)->latest()->first();
        if (!$invitation || !$invitation->selected_html_template) {
            return response("<div style='padding:40px; text-align:center; color:#888; font-family: sans-serif;'>The host has not setup their invitation template yet.</div>", 200);
        }

        $isBuiltinTemplate = in_array(
            strtolower(basename($invitation->selected_html_template)),
            \App\Services\InvitationTemplateService::BUILTIN_TEMPLATES,
            true
        );

        $html = \App\Services\InvitationTemplateService::render(
            $invitation->selected_html_template,
            (int) $hostId,
            $invitation,
            $guest,
            [],
            !$isBuiltinTemplate
        );

        if ($html === null) {
            return response("<div style='padding:30px; text-align:center; color:#dc3545; font-family: sans-serif;'><strong>Template Not Found</strong></div>", 200);
        }

        // --- STICKY RSVP INJECTION ---
        $rsvpHtml = $this->generateStickyRsvpHtml($guest);

        // Inject FontAwesome for RSVP icons if not present
        if (!str_contains($html, 'font-awesome')) {
            $faLink = '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">';
            if (str_contains($html, '</head>')) {
                $html = str_replace('</head>', $faLink . "\n</head>", $html);
            } else {
                $html = $faLink . "\n" . $html;
            }
        }

        // Add padding to body so sticky footer doesn't overlap content
        $paddingStyle = '<style>body { padding-bottom: 100px !important; }</style>';
        if (str_contains($html, '</head>')) {
            $html = str_replace('</head>', $paddingStyle . "\n</head>", $html);
        } else {
            $html = $paddingStyle . "\n" . $html;
        }

        if (str_contains($html, '</body>')) {
            $html = str_replace('</body>', $rsvpHtml . "\n</body>", $html);
        } else {
            $html .= $rsvpHtml;
        }

        return response($html, 200)->header('Content-Type', 'text/html');
    }

    public function showGallery($uuid)
    {
        $phone = session('guest_phone');
        $column = \Illuminate\Support\Str::isUuid($uuid) ? 'uuid' : 'id';
        $invite = GuestList::where($column, $uuid)->where('guest_number', $phone)->with('host')->firstOrFail();

        if ($invite->host && $invite->host->package_expires_at && \Carbon\Carbon::parse($invite->host->package_expires_at)->endOfDay()->isPast()) {
            return abort(403, 'This wedding invitation is no longer active.');
        }

        $host_id = $invite->host_id;
        $pictures = Pictures::where('host_id', $host_id)->get();
        $albums = Albums::where('host_id', $host_id)->get();
        $videos = Videos::where('host_id', $host_id)->get();
        return view('guest.gallery', compact('invite', 'pictures', 'albums', 'videos'));
    }

    public function showHostFamilyDetails($uuid)
    {
        $phone = session('guest_phone');
        $column = \Illuminate\Support\Str::isUuid($uuid) ? 'uuid' : 'id';
        $invite = GuestList::where($column, $uuid)->where('guest_number', $phone)->with('host')->firstOrFail();

        if ($invite->host && $invite->host->package_expires_at && \Carbon\Carbon::parse($invite->host->package_expires_at)->endOfDay()->isPast()) {
            return abort(403, 'This wedding invitation is no longer active.');
        }

        $host_id = $invite->host_id;
        $hfamily = HostFamilyDetails::where('host_id', $host_id)->with('background')->first();
        return view('guest.hfamily', compact('invite', 'hfamily'));
    }

    public function editProfile($uuid)
    {
        $column = \Illuminate\Support\Str::isUuid($uuid) ? 'uuid' : 'id';
        $invite = GuestList::where($column, $uuid)->with('host')->firstOrFail();

        if ($invite->host && $invite->host->package_expires_at && \Carbon\Carbon::parse($invite->host->package_expires_at)->endOfDay()->isPast()) {
            return abort(403, 'This wedding invitation is no longer active.');
        }

        return view('guest.profile', compact('invite'));
    }

    public function updateProfile(Request $request, $uuid)
    {
        $column = \Illuminate\Support\Str::isUuid($uuid) ? 'uuid' : 'id';
        $invite = GuestList::where($column, $uuid)->firstOrFail();
        $validated = $request->validate([
            'guest_email' => 'nullable',
            'relation' => 'nullable|in:bride,groom',
            'gender' => 'nullable|in:male,female,other',
            'alternate_number' => 'nullable',
            'whatsapp_number' => 'nullable',
            'age' => 'nullable',
            'complex' => 'nullable',
            'floor' => 'nullable',
            'door_no' => 'nullable',
            'street_name' => 'nullable',
            'pincode' => 'nullable',
            'area_name' => 'nullable',
            'district' => 'nullable',
            'state' => 'nullable',
            'circle' => 'nullable',
            'country' => 'nullable',
            'location_map' => 'nullable',
        ]);
        $invite->update($validated);
        return redirect()->route('guest.wedding.details', $uuid)->with('success', 'Profile Updated');
    }
    public function getPreviousDetails()
    {
        $phone = session('guest_phone');

        // Find the latest record with this phone number that HAS an address (pincode)
        // We exclude the current one if needed, but 'latest' usually works best
        $previous = GuestList::where('guest_number', $phone)
            ->whereNotNull('pincode')
            ->latest('updated_at')
            ->first();

        if ($previous) {
            return response()->json([
                'success' => true,
                'data' => $previous
            ]);
        }

        return response()->json(['success' => false]);
    }
    private function generateStickyRsvpHtml($guest)
    {
        $updateRoute = route('guest.update_status', $guest->uuid);
        $csrfToken = csrf_token();

        // GuestList uses 'status' not 'rsvp_status' in this codebase flow
        $status = $guest->status ?? 'pending';
        $statusText = 'Pending';
        $statusColor = 'orange';
        $statusIcon = 'fa-hourglass-half';

        if ($status === 'accepted') {
            $statusText = 'Accepted';
            $statusColor = 'green';
            $statusIcon = 'fa-check';
        } elseif ($status === 'declined' || $status === 'rejected') {
            $statusText = 'Declined';
            $statusColor = 'red';
            $statusIcon = 'fa-times';
        }

        $html = '
        <div style="position: fixed; bottom: 0; left: 0; width: 100%; background: rgba(255, 255, 255, 0.95); backdrop-filter: blur(10px); box-shadow: 0 -4px 15px rgba(0, 0, 0, 0.1); padding: 15px 20px; display: flex; justify-content: center; align-items: center; gap: 15px; z-index: 1000; box-sizing: border-box; border-top-left-radius: 20px; border-top-right-radius: 20px; border-top: 1px solid #d4af37; font-family: sans-serif;">
            <div style="font-weight: 600; color: #333;">Your RSVP: <span style="color: ' . $statusColor . ';"><i class="fas ' . $statusIcon . '"></i> ' . $statusText . '</span></div>
        ';

        if ($status === 'pending') {
            $html .= '
            <form action="' . $updateRoute . '" method="POST" style="margin: 0; display: inline-block;">
                <input type="hidden" name="_token" value="' . $csrfToken . '">
                <input type="hidden" name="status" value="accepted">
                <button type="submit" style="padding: 10px 20px; border-radius: 50px; border: none; font-weight: bold; cursor: pointer; background: linear-gradient(135deg, #d63384, #b02663); color: white; transition: 0.2s ease; box-shadow: 0 4px 15px rgba(214, 51, 132, 0.3);">
                    <i class="fas fa-check"></i> Accept with Pleasure
                </button>
            </form>
            <form action="' . $updateRoute . '" method="POST" style="margin: 0; display: inline-block;">
                <input type="hidden" name="_token" value="' . $csrfToken . '">
                <input type="hidden" name="status" value="declined">
                <button type="submit" style="padding: 10px 20px; border-radius: 50px; border: 2px solid #888; font-weight: bold; cursor: pointer; background: transparent; color: #888; transition: 0.2s ease;">
                    <i class="fas fa-times"></i> Decline with Regret
                </button>
            </form>
            ';
        } else {
            $html .= '
            <form action="' . $updateRoute . '" method="POST" style="margin: 0; display: inline-block;">
                <input type="hidden" name="_token" value="' . $csrfToken . '">
                <input type="hidden" name="status" value="pending">
                <button type="submit" style="padding: 8px 16px; border-radius: 50px; border: 2px solid #d63384; font-weight: bold; cursor: pointer; background: transparent; color: #d63384; transition: 0.2s ease; font-size: 0.85rem;">
                    <i class="fas fa-undo"></i> Change RSVP
                </button>
            </form>
            ';
        }

        $html .= '</div>';

        return $html;
    }
}
