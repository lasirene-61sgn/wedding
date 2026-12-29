<?php

namespace App\Http\Controllers\Host;

use App\Http\Controllers\Controller;
use App\Imports\GuestListimport;
use App\Models\Ceramonies;
use App\Models\GuestCategory;
use App\Models\GuestFamilyMember;
use App\Models\GuestList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use App\Services\InvitationService;

class GuestListController extends Controller
{
    public function index(Request $request)
    {
        $query = GuestList::with(['ceramony', 'category'])->where('host_id', Auth::id());
        if ($request->has('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('guest_name', 'like', '%' . $request->search . '%')
                    ->orWhere('guest_number', 'like', '%' . $request->search . '%');
            });
        }

        // 2. Filter by Ceremony
        if ($request->filled('ceramony_id')) {
            $query->where('ceramony_id', $request->ceramony_id);
        }

        // 3. Filter by Status (Example: Not Invited yet)
        if ($request->filled('status')) {
            $query->where('invitation_sent', $request->status == 'sent' ? 1 : 0);
        }
        $categories = GuestCategory::where('host_id', Auth::id())->get();
        $guestlists = $query->latest()->paginate(10)->withQueryString();
        $ceramonies = Ceramonies::where('host_id', Auth::id())->get();

        $saveDate = \App\Models\SaveDate::where('host_id', Auth::id())->latest()->first();
        $invitation = \App\Models\Invitation::where('host_id', Auth::id())->latest()->first();

        $saveDateTemplates = \App\Services\SaveDateTemplateService::getTemplates();
        $invitationTemplates = [
            ['id' => 'invitation/happywed.html', 'name' => 'Floral Elegance (Lavender)'],
            ['id' => 'invitation/happywedtwo.html', 'name' => 'Golden Classic (Mughal Art)'],
            ['id' => 'invitation/happywedsix.html', 'name' => 'Royal Saffron (Traditional)'],
            ['id' => 'invitation/happywedseven.html', 'name' => 'Botanical Garden (Ivory & Gold)'],
        ];

        $activeSaveDateTemplate = ($saveDate && !empty($saveDate->template))
            ? $saveDate->template
            : 'savethedate/invitation.html';

        $activeInvitationTemplate = ($invitation && !empty($invitation->selected_html_template))
            ? $invitation->selected_html_template
            : 'invitation/happywed.html';

        return view('host.guestlist.index', compact(
            'guestlists',
            'ceramonies',
            'categories',
            'saveDate',
            'invitation',
            'saveDateTemplates',
            'invitationTemplates',
            'activeSaveDateTemplate',
            'activeInvitationTemplate'
        ));
    }
    public function show($id)
    {
        $guestlist = GuestList::where('id', $id)->where('host_id', Auth::id())->firstOrFail();
        return view('host.guestlist.show', compact('guestlist'));
    }

    public function previewTemplate(Request $request)
    {
        $hostId = Auth::guard('host')->id() ?? Auth::id();
        $invitation = \App\Models\Invitation::where('host_id', $hostId)->latest()->first();
        $template = $request->query('template')
            ?? ($invitation->selected_html_template ?? 'invitation/happywed.html');

        $html = \App\Services\InvitationTemplateService::render(
            $template,
            (int) $hostId,
            $invitation,
            null,
            [],
            false
        );

        if ($html === null) {
            return response("<div style='padding:30px; text-align:center; color:#dc3545; font-family: sans-serif;'><strong>Template Not Found:</strong> Could not resolve file path for <code>" . htmlspecialchars(ltrim($template, '/\\')) . "</code></div>", 200);
        }

        return response($html, 200)->header('Content-Type', 'text/html');
    }

    public function previewSaveDate(Request $request)
    {
        $hostId = Auth::guard('host')->id() ?? Auth::id();
        $invitation = \App\Models\Invitation::where('host_id', $hostId)->latest()->first();
        $saveDate = \App\Models\SaveDate::where('host_id', $hostId)->latest()->first();
        $template = $request->query('template')
            ?? (($saveDate && !empty($saveDate->template)) ? $saveDate->template : 'savethedate/invitation.html');

        $html = \App\Services\SaveDateTemplateService::render($template, $invitation, $saveDate);

        if (!$html) {
            return response("<div style='padding:40px; text-align:center; font-family:sans-serif;'>No Save The Date template selected. Please configure your Save The Date in Host Panel.</div>");
        }

        return response($html, 200)->header('Content-Type', 'text/html');
    }

    public function create()
    {
        $ceramonies = Ceramonies::where('host_id', Auth::id())->get();
        $categories = GuestCategory::where('host_id', Auth::id())->get();
        return view('host.guestlist.create', compact('ceramonies', 'categories'));
    }
    public function store(Request $request)
    {
        $host = Auth::user();
        if ($host->package) {
            $currentGuestCount = GuestList::where('host_id', $host->id)->count();
            // Assuming guest_limit is a numeric string or integer. If it says "Unlimited", bypass.
            $guestLimitStr = strtolower(trim($host->package->guest_limit));
            if ($guestLimitStr !== 'unlimited' && is_numeric($guestLimitStr)) {
                if ($currentGuestCount >= (int) $guestLimitStr) {
                    return redirect()->back()->with('error', 'Guest limit reached for your current package. Please upgrade to add more guests.');
                }
            }
        }

        $validated = $request->validate([
            'category_id' => 'nullable|exists:guest_categories,id',
            'ceramony_id' => 'nullable|exists:ceramonies,id',
            'guest_name' => 'required',
            'guest_number' => [
                'required',
                function ($attribute, $value, $fail) {
                    $exists = \App\Models\GuestList::where('host_id', Auth::id())
                        ->where('guest_number', $value)
                        ->where('invitation_sent', true)
                        ->exists();
                    if ($exists) {
                        $fail('An invitation has already been sent to this mobile number. You cannot add it again.');
                    }
                },
            ],
            'guest_email' => 'nullable',
            'relation' => 'nullable|in:bride,groom,bride_parent,groom_parent',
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
            'family' => 'nullable|array',
            'family.*.name' => 'required_with:family|string',
            'family.*.mobile' => 'nullable',
            'family.*.whatsapp_number' => 'nullable',
            'family.*.realtion' => 'nullable',
            'family.*.age' => 'nullable',
            'family.*.email' => 'nullable',
            'family.*.gender' => 'nullable',
        ]);
        $validated['host_id'] = Auth::id();

        if (!empty($validated['category_id'])) {
            $category = GuestCategory::find($validated['category_id']);
            if ($category) {
                $ceremonyIds = collect($category->ceremony_ids ?? [])->map(function ($item) {
                    return is_array($item) ? ($item['id'] ?? null) : $item;
                })->filter()->toArray();

                $validCeremonies = Ceramonies::whereIn('id', $ceremonyIds)->get();
                $allCeremonyNames = $validCeremonies->pluck('ceramony_name')->implode(', ');

                $validated['assigned_ceremonies'] = $allCeremonyNames;
                $validated['ceramony_id'] = $validCeremonies->first() ? $validCeremonies->first()->id : null;
            }
        }

        $guest = GuestList::create($validated);
        if ($request->has('family')) {
            foreach ($request->family as $member) {
                $guest->familyMembers()->create($member);
            }
        }
        return redirect()->route('host.guestlist.index')->with('success', 'Guest Added Successfully');
    }

    public function edit($id)
    {
        $guestlist = GuestList::with('familyMembers')
            ->where('id', $id)
            ->where('host_id', Auth::id())->firstOrFail();
        $ceramonies = Ceramonies::where('host_id', Auth::id())->get();
        $categories = GuestCategory::where('host_id', Auth::id())->get();
        return view('host.guestlist.edit', compact('guestlist', 'ceramonies', 'categories', ));
    }

    public function update(Request $request, $id)
    {
        $guestlist = GuestList::where('id', $id)->where('host_id', Auth::id())->firstOrFail();
        $validated = $request->validate([
            'category_id' => 'nullable|exists:guest_categories,id',
            'ceramony_id' => 'nullable|exists:ceramonies,id',
            'guest_name' => 'required',
            'guest_number' => [
                'required',
                function ($attribute, $value, $fail) use ($id) {
                    $exists = \App\Models\GuestList::where('host_id', Auth::id())
                        ->where('guest_number', $value)
                        ->where('invitation_sent', true)
                        ->where('id', '!=', $id)
                        ->exists();
                    if ($exists) {
                        $fail('An invitation has already been sent to this mobile number. You cannot use it for another guest.');
                    }
                },
            ],
            'guest_email' => 'nullable',
            'relation' => 'nullable|in:bride,groom,bride_parent,groom_parent',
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
            'ceremony_ids' => 'nullable|array',
            'family' => 'nullable|array',
            'family.*.name' => 'required_with:family|string',
            'family.*.mobile' => 'nullable',
            'family.*.whatsapp_number' => 'nullable',
            'family.*.realtion' => 'nullable',
            'family.*.age' => 'nullable',
            'family.*.email' => 'nullable',
            'family.*.gender' => 'nullable',
        ]);

        if (!empty($validated['category_id'])) {
            $category = GuestCategory::find($validated['category_id']);
            if ($category) {
                $ceremonyIds = collect($category->ceremony_ids ?? [])->map(function ($item) {
                    return is_array($item) ? ($item['id'] ?? null) : $item;
                })->filter()->toArray();

                $validCeremonies = Ceramonies::whereIn('id', $ceremonyIds)->get();
                $allCeremonyNames = $validCeremonies->pluck('ceramony_name')->implode(', ');

                $guestlist->assigned_ceremonies = $allCeremonyNames;
                $guestlist->ceramony_id = $validCeremonies->first() ? $validCeremonies->first()->id : null;
                // clear ceremony_ids so it doesn't overwrite below
                unset($request['ceremony_ids']);
            }
        }

        if ($request->has('ceremony_ids')) {
            $validCeremonies = Ceramonies::whereIn('id', $request->ceremony_ids)->get();
            $allCeremonyNames = $validCeremonies->pluck('ceramony_name')->implode(', ');

            $guestlist->assigned_ceremonies = $allCeremonyNames;
            $guestlist->ceramony_id = $validCeremonies->first() ? $validCeremonies->first()->id : null;
        } elseif (empty($validated['category_id'])) {
            $guestlist->assigned_ceremonies = '';
            $guestlist->ceramony_id = null;
        }

        if ($request->has('family')) {
            GuestFamilyMember::where('guest_list_id', $guestlist->id)->delete();

            foreach ($request->family as $member) {
                $newMember = new \App\Models\GuestFamilyMember();

                // FORCE the ID here
                $newMember->guest_list_id = $guestlist->id;

                // Assign other fields
                $newMember->name = $member['name'];
                $newMember->mobile = $member['mobile'] ?? null;
                $newMember->whatsapp_number = $member['whatsapp_number'] ?? null;
                $newMember->relation = $member['relation'] ?? null;
                $newMember->gender = $member['gender'] ?? null;
                $newMember->age = $member['age'] ?? null;

                $newMember->save();
            }
        }
        if ($guestlist->invitation_sent) {
            unset($validated['guest_number']);
            unset($validated['whatsapp_number']);
        }

        $guestlist->update($validated);
        return redirect()->route('host.guestlist.index')->with('Success', 'Guest List Updated');
    }

    public function destroy($id)
    {
        $guest = GuestList::where('id', $id)->where('host_id', Auth::id())->firstOrFail();
        $guest->delete();
        return redirect()->route('host.guestlist.index')->with('Suceess', 'Guest Deleted');
    }

    public function downloadSample()
    {
        return Excel::download(new \App\Exports\GuestListSampleExport(), 'wedding_guests_template.xlsx');
    }

    public function import(Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:csv,txt,xlsx|max:5048',
        ]);

        // Note: For full accuracy, you should count the rows in the excel file first,
        // but for now, we enforce limits after or before based on basic checks.
        // A simple check if they are already at limit:
        $host = Auth::user();
        if ($host->package) {
            $currentGuestCount = GuestList::where('host_id', $host->id)->count();
            $guestLimitStr = strtolower(trim($host->package->guest_limit));
            if ($guestLimitStr !== 'unlimited' && is_numeric($guestLimitStr)) {
                if ($currentGuestCount >= (int) $guestLimitStr) {
                    return redirect()->back()->with('error', 'Guest limit reached for your current package. Cannot import more guests.');
                }
            }
        }

        Excel::import(new GuestListimport(Auth::id()), $request->file('file'));
        return redirect()->route('host.guestlist.index')->with('Success', 'Guest List Imported');
    }

    public function bulkSend(Request $request, InvitationService $invitationService)
    {
        $request->validate([
            'ids' => 'required|array',
            'category_id' => 'nullable|exists:guest_categories,id',
            'channels' => 'nullable|array',
            'invitation_template' => 'nullable|string',
        ]);

        if ($request->filled('invitation_template')) {
            $invitation = \App\Models\Invitation::where('host_id', Auth::id())->latest()->first();
            if ($invitation) {
                $invitation->selected_html_template = $request->invitation_template;
                $invitation->save();

                // Remove any stale GrapesJS custom HTML so the newly selected template renders for guests
                $customFilepath = public_path('uploads/host_templates/host_' . Auth::id() . '_inv_' . $invitation->id . '.html');
                if (file_exists($customFilepath)) {
                    @unlink($customFilepath);
                }
            }
        }

        $invitationExists = \App\Models\Invitation::where('host_id', Auth::id())->exists();
        if (!$invitationExists) {
            return back()->with('error', 'Please configure your Invitation Details first before sending messages.');
        }

        $selectedChannels = $request->channels ?? [];
        $host = Auth::user();
        $package = $host->package;

        // --- Per-channel effective limit check ---
        if (count($selectedChannels) > 0) {
            $channelLimitMap = [
                'whatsapp' => ['limit' => $host->effectiveWhatsappLimit(), 'sent_field' => 'whatsapp_sent_count'],
                'sms' => ['limit' => $host->effectiveSmsLimit(), 'sent_field' => 'sms_sent_count'],
                'email' => ['limit' => $host->effectiveEmailLimit(), 'sent_field' => 'email_sent_count'],
            ];

            // Count ALL selected guests that will receive an invitation
            $newSendCount = GuestList::whereIn('id', $request->ids)
                ->where('host_id', Auth::id())
                ->count();

            foreach ($selectedChannels as $channel) {
                if (!isset($channelLimitMap[$channel]))
                    continue;

                $limit = $channelLimitMap[$channel]['limit'];
                if ($limit <= 0)
                    continue; // 0 means unlimited for this channel

                $sentField = $channelLimitMap[$channel]['sent_field'];
                $alreadySent = (int) ($host->$sentField ?? 0);
                if (($alreadySent + $newSendCount) > $limit) {
                    return back()->with(
                        'error',
                        ucfirst($channel) . ' limit reached! Your combined limit is ' . $limit .
                        ' ' . ucfirst($channel) . ' messages. You have already sent ' . $alreadySent . '.'
                    );
                }
            }
        }

        $category = GuestCategory::find($request->category_id);
        $ceremonyIds = collect($category ? ($category->ceremony_ids ?? []) : [])->map(function ($item) {
            return is_array($item) ? ($item['id'] ?? null) : $item;
        })->filter()->toArray();
        $allCeremonyNames = Ceramonies::whereIn('id', $ceremonyIds)->pluck('ceramony_name')->implode(', ');

        $channelsString = implode(', ', $selectedChannels);
        $guests = GuestList::whereIn('id', $request->ids)
            ->where('host_id', Auth::id())
            ->get();

        $skipped = 0;
        $actualSendCount = 0;

        foreach ($guests as $guest) {
            // Allow sending invitation regardless of whether save the date was sent
            $canSendInvitation = true;

            $catId = $request->category_id ?? $guest->category_id;
            if (!$catId) {
                $skipped++;
                continue;
            }

            if ($request->category_id) {
                $category = GuestCategory::find($request->category_id);
                $ceremonyIds = collect($category ? ($category->ceremony_ids ?? []) : [])->map(function ($item) {
                    return is_array($item) ? ($item['id'] ?? null) : $item;
                })->filter()->toArray();

                $validCeremonies = Ceramonies::whereIn('id', $ceremonyIds)->get();
                $allCeremonyNames = $validCeremonies->pluck('ceramony_name')->implode(', ');
            } else {
                $allCeremonyNames = $guest->assigned_ceremonies;
                $validCeremonies = collect();
            }

            if ($canSendInvitation && count($selectedChannels) > 0) {
                $invitationService->sendBulkInvitations($guest, $selectedChannels, $allCeremonyNames);
                $actualSendCount++;
            }

            $updateData = [
                'send_via' => $channelsString,
                'invitation_sent' => ($canSendInvitation && $request->has('channels')) ? true : $guest->invitation_sent,
            ];

            if ($request->category_id) {
                $updateData['category_id'] = $request->category_id;
                $updateData['assigned_ceremonies'] = $allCeremonyNames;
                $updateData['ceramony_id'] = $validCeremonies->first() ? $validCeremonies->first()->id : null;
            }

            $guest->update($updateData);
        }

        // Update per-channel sent counts
        if ($actualSendCount > 0) {
            foreach ($selectedChannels as $channel) {
                if ($channel === 'whatsapp')
                    $host->whatsapp_sent_count = ($host->whatsapp_sent_count ?? 0) + $actualSendCount;
                if ($channel === 'sms')
                    $host->sms_sent_count = ($host->sms_sent_count ?? 0) + $actualSendCount;
                if ($channel === 'email')
                    $host->email_sent_count = ($host->email_sent_count ?? 0) + $actualSendCount;
            }
            $host->save();
        }

        if ($skipped > 0) {
            return back()->with('success', 'Operation completed. Note: ' . $skipped . ' guest(s) were skipped because they have no category assigned.');
        }

        return back()->with('success', 'Invitations sent successfully!');
    }
    public function bulkSaveDate(Request $request, InvitationService $invitationService)
    {
        $request->validate([
            'ids' => 'required|array',
            'channels' => 'nullable|array',
            'savedate_template' => 'nullable|string',
        ]);

        if ($request->filled('savedate_template')) {
            $saveDate = \App\Models\SaveDate::firstOrCreate(['host_id' => Auth::id()]);
            $saveDate->template = $request->savedate_template;
            $saveDate->save();
        }

        $invitationExists = \App\Models\Invitation::where('host_id', Auth::id())->exists();
        if (!$invitationExists) {
            return back()->with('error', 'Please configure your Invitation Details first before sending Save the Dates.');
        }

        $selectedChannels = $request->channels ?? [];
        $host = Auth::user();
        $package = $host->package;

        // --- Per-channel effective limit check ---
        if (count($selectedChannels) > 0) {
            $channelLimitMap = [
                'whatsapp' => ['limit' => $host->effectiveWhatsappLimit(), 'sent_field' => 'whatsapp_sent_count'],
                'sms' => ['limit' => $host->effectiveSmsLimit(), 'sent_field' => 'sms_sent_count'],
                'email' => ['limit' => $host->effectiveEmailLimit(), 'sent_field' => 'email_sent_count'],
            ];

            // Count ALL selected guests that will receive a Save the Date (must have a category)
            $newSendCount = GuestList::whereIn('id', $request->ids)
                ->where('host_id', Auth::id())
                ->whereNotNull('category_id')
                ->count();

            foreach ($selectedChannels as $channel) {
                if (!isset($channelLimitMap[$channel]))
                    continue;

                $limit = $channelLimitMap[$channel]['limit'];
                if ($limit <= 0)
                    continue; // 0 means unlimited for this channel

                $sentField = $channelLimitMap[$channel]['sent_field'];
                $alreadySent = (int) ($host->$sentField ?? 0);
                if (($alreadySent + $newSendCount) > $limit) {
                    return back()->with(
                        'error',
                        ucfirst($channel) . ' limit reached! Your combined limit is ' . $limit .
                        ' ' . ucfirst($channel) . ' messages. You have already sent ' . $alreadySent . '.'
                    );
                }
            }
        }

        $guests = GuestList::whereIn('id', $request->ids)
            ->where('host_id', Auth::id())
            ->get();

        $skipped = 0;
        $actualSendCount = 0;

        foreach ($guests as $guest) {
            if (!$guest->category_id) {
                $skipped++;
                continue;
            }

            if (count($selectedChannels) > 0) {
                $invitationService->sendBulkSaveDate($guest, $selectedChannels);
                $actualSendCount++;
            }

            $guest->update(['save_date_sent' => true]);
        }

        // Update per-channel sent counts
        if ($actualSendCount > 0) {
            foreach ($selectedChannels as $channel) {
                if ($channel === 'whatsapp')
                    $host->whatsapp_sent_count = ($host->whatsapp_sent_count ?? 0) + $actualSendCount;
                if ($channel === 'sms')
                    $host->sms_sent_count = ($host->sms_sent_count ?? 0) + $actualSendCount;
                if ($channel === 'email')
                    $host->email_sent_count = ($host->email_sent_count ?? 0) + $actualSendCount;
            }
            $host->save();
        }

        if ($skipped > 0) {
            return back()->with('success', 'Save the Date operation completed. ' . $skipped . ' guest(s) were skipped because they have no category assigned.');
        }

        return back()->with('success', 'Save the Date sent successfully!');
    }


    public function sendReminders(Request $request, InvitationService $invitationService)
    {
        $mediaType = $request->input('media_type', 'image');
        if (!in_array($mediaType, ['image', 'video'], true)) {
            $mediaType = 'image';
        }

        $fileRule = $mediaType === 'video'
            ? 'required|file|mimes:mp4,mov,avi,webm,3gp|max:16384'
            : 'required|image|mimes:jpeg,png,jpg,gif,webp|max:4096';

        $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',
            'media_type' => 'required|in:image,video',
            'reminder_media' => $fileRule,
            'channels' => 'nullable|array',
        ]);

        $host = Auth::user();

        $invitationExists = \App\Models\Invitation::where('host_id', $host->id)->exists();
        if (!$invitationExists) {
            return back()->with('error', 'Please configure your Invitation Details first before sending Reminders.');
        }

        if ($request->hasFile('reminder_media')) {
            $newFileSize = $request->file('reminder_media')->getSize();
            if (!\App\Services\StorageService::hasSufficientStorage(Auth::id(), $newFileSize)) {
                return redirect()->back()->with('error', 'Storage limit reached. Please upgrade your package to upload more files.');
            }
            $mediaPath = $request->file('reminder_media')->store('reminders', 'public');
            if ($mediaType === 'video') {
                $host->reminder_video = $mediaPath;
            } else {
                $host->reminder_image = $mediaPath;
            }
            $host->reminder_media_type = $mediaType;
        }

        $host->reminders_active = true;
        $host->save();

        $selectedChannels = $request->input('channels', ['whatsapp']);
        if (empty($selectedChannels)) {
            $selectedChannels = ['whatsapp'];
        }

        $guests = \App\Models\GuestList::whereIn('id', $request->ids)
            ->where('host_id', $host->id)
            ->get();

        $eligibleCount = $guests->filter(fn ($g) => !empty($g->category_id))->count();

        // Use effective limits (package + addons)
        $channelLimitMap = [
            'whatsapp' => ['limit' => $host->effectiveWhatsappLimit(), 'sent_field' => 'whatsapp_sent_count'],
            'sms' => ['limit' => $host->effectiveSmsLimit(), 'sent_field' => 'sms_sent_count'],
            'email' => ['limit' => $host->effectiveEmailLimit(), 'sent_field' => 'email_sent_count'],
        ];

        foreach ($selectedChannels as $channel) {
            if (!isset($channelLimitMap[$channel])) {
                continue;
            }
            $limit = $channelLimitMap[$channel]['limit'];
            if ($limit <= 0) {
                continue;
            }
            $sentField = $channelLimitMap[$channel]['sent_field'];
            $alreadySent = (int) ($host->$sentField ?? 0);
            if (($alreadySent + $eligibleCount) > $limit) {
                return back()->with(
                    'error',
                    ucfirst($channel) . ' limit reached! Your combined limit is ' . $limit .
                    ' ' . ucfirst($channel) . ' messages. You have already sent ' . $alreadySent . '.'
                );
            }
        }

        $skipped = 0;
        $sentCount = 0;
        $failedCount = 0;

        foreach ($guests as $guest) {
            if (!$guest->category_id) {
                $skipped++;
                continue;
            }

            $delivered = $invitationService->sendBulkReminders($guest, $selectedChannels, '', $mediaType);

            $guest->update([
                'reminder_sent' => $delivered,
                'reminder_scheduled' => true,
                'reminder_media_type' => $mediaType,
                'reminder_status' => $delivered ? 'sent' : 'failed',
                'reminder_sent_at' => now(),
            ]);

            if ($delivered) {
                $sentCount++;
            } else {
                $failedCount++;
            }
        }

        if ($sentCount > 0) {
            $host->reminders_sent_count = ($host->reminders_sent_count ?? 0) + $sentCount;
            foreach ($selectedChannels as $channel) {
                if ($channel === 'whatsapp') {
                    $host->whatsapp_sent_count = ($host->whatsapp_sent_count ?? 0) + $sentCount;
                } elseif ($channel === 'sms') {
                    $host->sms_sent_count = ($host->sms_sent_count ?? 0) + $sentCount;
                } elseif ($channel === 'email') {
                    $host->email_sent_count = ($host->email_sent_count ?? 0) + $sentCount;
                }
            }
            $host->save();
        }

        $parts = ["Reminders processed: {$sentCount} sent"];
        if ($failedCount > 0) {
            $parts[] = "{$failedCount} failed";
        }
        if ($skipped > 0) {
            $parts[] = "{$skipped} skipped (no category assigned)";
        }

        return back()->with('success', implode(', ', $parts) . '.');
    }
}
