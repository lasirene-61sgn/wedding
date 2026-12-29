<?php

namespace App\Http\Controllers\Host;

use App\Http\Controllers\Controller;
use App\Models\CategoryVenue;
use App\Models\Ceramonies;
use App\Models\CeramonyBackground;
use App\Models\Invitation;
use App\Models\Pictures;
use App\Models\Albums;
use App\Models\Videos;
use App\Models\SaveDate;
use App\Models\VenueName;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class InvitationController extends Controller
{
    public function index()
    {
        $invitations = Invitation::where('host_id', Auth::id())->get();
        return view('host.invitation.index', compact('invitations'));
    }

    public function create()
    {
        $venues = VenueName::where(function ($query) {
            $query->where('host_id', Auth::id())->orWhereNull('host_id');
        })->get();
        $backgrounds = CeramonyBackground::all();

        return view('host.invitation.create', compact('venues', 'backgrounds'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'venue_id' => 'nullable|exists:venue_names,id',
            'invite' => 'nullable|in:brideparents,groomparents,bride,groom,weddingcouple',
            'bride_name' => 'required|string',
            'bride_number' => 'required|string',
            'bride_email' => 'nullable|email',
            'bride_father_name' => 'required|string',
            'bride_mother_name' => 'required|string',
            'groom_name' => 'required|string',
            'groom_number' => 'required|string',
            'groom_email' => 'nullable|email',
            'groom_father_name' => 'required|string',
            'groom_mother_name' => 'required|string',
            'wedding_date' => 'nullable|date',
            'wedding_time' => 'nullable',
            'wedding_image' => 'nullable|mimes:jpeg,png,svg,gif,webp,avif|max:3048',
            'selected_background_id' => 'nullable|exists:ceramony_backgrounds,id',
            'selected_html_template' => 'nullable|string',
            'text_color' => 'nullable|string|max:7',
            'details_color' => 'nullable|string|max:7',
            'text_positions' => 'nullable|string',
            'custom_canvas_texts' => 'nullable|string'
        ]);

        $validated['host_id'] = Auth::id();
        $validated['is_main'] = false;

        $host = Auth::user();
        if ($host && $host->package) {
            $limit = (int) $host->package->invitaion;
            if ($limit > 0) {
                $count = Invitation::where('host_id', $host->id)->count();
                if ($count >= $limit) {
                    return redirect()->back()->withInput()->with('error', 'Invitation limit reached. Your current plan allows up to ' . $limit . ' invitations. Please upgrade your package to add more.');
                }
            }
        }

        if (isset($validated['text_positions'])) {
            $validated['text_positions'] = json_decode($validated['text_positions'], true);
        }

        if (isset($validated['custom_canvas_texts'])) {
            $validated['custom_canvas_texts'] = json_decode($validated['custom_canvas_texts'], true);
        }

        if ($request->hasFile('wedding_image')) {
            $newFileSize = $request->file('wedding_image')->getSize();
            if (class_exists('\App\Services\StorageService') && !\App\Services\StorageService::hasSufficientStorage(Auth::id(), $newFileSize)) {
                return redirect()->back()->with('error', 'Storage limit reached. Please upgrade your package to upload more files.');
            }
            $validated['wedding_image'] = $request->file('wedding_image')->store('wedding_images', 'public');
        }

        $invitation = Invitation::create($validated);

        if (!empty($invitation->wedding_date) && !empty($invitation->wedding_time) && !empty($invitation->venue_id)) {
            $category = CategoryVenue::firstOrCreate(['category_name' => 'Wedding']);
            Ceramonies::create([
                'host_id' => Auth::id(),
                'category_id' => $category->id,
                'venue_id' => $invitation->venue_id,
                'ceramony_name' => 'Wedding: ' . $invitation->bride_name . ' & ' . $invitation->groom_name,
                'ceramony_date' => $invitation->wedding_date,
                'ceramony_time' => $invitation->wedding_time,
                'ceramony_image' => $invitation->wedding_image,
                'is_main' => true,
                'selected_background_id' => $invitation->selected_background_id,
                'selected_html_template' => $invitation->selected_html_template,
                'text_color' => $invitation->text_color,
                'details_color' => $invitation->details_color,
                'text_positions' => $invitation->text_positions,
                'custom_canvas_texts' => $invitation->custom_canvas_texts,
            ]);
        }

        SaveDate::create([
            'host_id' => Auth::id(),
            'invitation_id' => $invitation->id,
            'image' => $invitation->wedding_image,
            'message' => 'Save the date! We are getting married.',
        ]);

        return redirect()->route('host.invitation.index')->with('Message', 'Invitation Created Successfully');
    }

    public function edit($id)
    {
        $invitation = Invitation::where('id', $id)->where('host_id', Auth::id())->firstOrFail();
        $venues = VenueName::where(function ($query) {
            $query->where('host_id', Auth::id())->orWhereNull('host_id');
        })->get();
        $backgrounds = CeramonyBackground::all();

        $categories = CategoryVenue::all();
        $htmlTemplates = [];
        foreach ($categories as $category) {
            if (is_array($category->sub_categories)) {
                foreach ($category->sub_categories as $sub) {
                    if (isset($sub['html_files']) && is_array($sub['html_files'])) {
                        foreach ($sub['html_files'] as $file) {
                            $htmlTemplates[] = [
                                'category' => $category->category_name,
                                'subcategory' => $sub['name'] ?? 'General',
                                'file' => $file
                            ];
                        }
                    }
                }
            }
        }

        $hostId = Auth::id();
        $ceremonies = Ceramonies::where('host_id', $hostId)->get();
        $pictures = Pictures::where('host_id', $hostId)->latest()->get();
        $albums = Albums::where('host_id', $hostId)->latest()->get();
        $videos = Videos::where('host_id', $hostId)->latest()->get();
        $saveDate = SaveDate::where('host_id', $hostId)->latest()->first();

        // Add 'categories' inside compact()
        return view('host.invitation.edit', compact('invitation', 'venues', 'backgrounds', 'htmlTemplates', 'categories', 'ceremonies', 'pictures', 'albums', 'videos', 'saveDate'));
    }

    public function update(Request $request, $id)
    {
        $invitation = Invitation::where('id', $id)->where('host_id', Auth::id())->firstOrFail();

        $validated = $request->validate([
            'venue_id' => 'nullable|exists:venue_names,id',
            'invite' => 'nullable|in:brideparents,groomparents,bride,groom,weddingcouple',
            'theme' => 'nullable|in:classic,royal,floral',
            'bride_name' => 'nullable|string',
            'bride_number' => 'nullable|string',
            'bride_email' => 'nullable|email',
            'bride_father_name' => 'nullable|string',
            'bride_mother_name' => 'nullable|string',
            'groom_name' => 'nullable|string',
            'groom_number' => 'nullable|string',
            'groom_email' => 'nullable|email',
            'groom_father_name' => 'nullable|string',
            'groom_mother_name' => 'nullable|string',
            'wedding_date' => 'nullable|date',
            'wedding_time' => 'nullable',
            'wedding_image' => 'nullable|mimes:jpeg,png,svg,gif,webp,avif|max:3048',
            'selected_background_id' => 'nullable|exists:ceramony_backgrounds,id',
            'selected_html_template' => 'nullable|string',
            'customized_html' => 'nullable|string',
            'customized_css' => 'nullable|string',
            'text_color' => 'nullable|string|max:7',
            'details_color' => 'nullable|string|max:7',
            'text_positions' => 'nullable|string',
            'custom_canvas_texts' => 'nullable|string'
        ]);

        if (isset($validated['text_positions']) && is_string($validated['text_positions'])) {
            $validated['text_positions'] = json_decode($validated['text_positions'], true);
        }

        if (isset($validated['custom_canvas_texts']) && is_string($validated['custom_canvas_texts'])) {
            $validated['custom_canvas_texts'] = json_decode($validated['custom_canvas_texts'], true);
        }

        // If the user selected a different template, delete their old custom HTML file
        $customFilename = "host_" . Auth::id() . "_inv_" . $invitation->id . ".html";
        $customFilepath = public_path('uploads/host_templates/' . $customFilename);

        if ($request->filled('selected_html_template') && $request->input('selected_html_template') !== $invitation->selected_html_template) {
            if (file_exists($customFilepath)) {
                unlink($customFilepath);
            }
        }

        // Save custom GrapesJS HTML output if they interacted with the Live Editor
        if (!empty($validated['customized_html'])) {
            $rawCss = $validated['customized_css'] ?? '';
            $rawHtml = $validated['customized_html'];

            $css = str_starts_with($rawCss, 'B64:') ? base64_decode(substr($rawCss, 4)) : $rawCss;
            $html = str_starts_with($rawHtml, 'B64:') ? base64_decode(substr($rawHtml, 4)) : $rawHtml;

            if (!empty($css)) {
                if (str_contains($html, '</head>')) {
                    $html = str_replace('</head>', "<style>$css</style>\n</head>", $html);
                } else {
                    $html = "<style>$css</style>\n" . $html;
                }
            }

            $directory = public_path('uploads/host_templates');
            if (!file_exists($directory)) {
                mkdir($directory, 0755, true);
            }

            file_put_contents($customFilepath, $html);

            // We DO NOT overwrite $validated['selected_html_template'] anymore!
            // We keep the original template path in the database so the Category/Subcategory dropdowns remember it.
        }

        if ($request->hasFile('wedding_image')) {
            if ($invitation->wedding_image) {
                Storage::disk('public')->delete($invitation->wedding_image);
            }
            $newFileSize = $request->file('wedding_image')->getSize();
            if (class_exists('\App\Services\StorageService') && !\App\Services\StorageService::hasSufficientStorage(Auth::id(), $newFileSize)) {
                return redirect()->back()->with('error', 'Storage limit reached. Please upgrade your package to upload more files.');
            }
            $validated['wedding_image'] = $request->file('wedding_image')->store('wedding_images', 'public');
        }

        $invitation->update($validated);

        // Update Main Ceremony record
        $mainCeremonyName = 'Wedding: ' . ($invitation->bride_name ?? '') . ' & ' . ($invitation->groom_name ?? '');
        if (!empty($invitation->wedding_date) && !empty($invitation->wedding_time) && !empty($invitation->venue_id)) {
            $category = CategoryVenue::firstOrCreate(['category_name' => 'Wedding']);
            Ceramonies::updateOrCreate(
                ['host_id' => Auth::id(), 'is_main' => true],
                [
                    'category_id' => $category->id,
                    'ceramony_name' => $mainCeremonyName,
                    'ceramony_date' => $invitation->wedding_date,
                    'ceramony_time' => $invitation->wedding_time,
                    'venue_id' => $invitation->venue_id,
                    'ceramony_image' => $invitation->wedding_image,
                    'selected_background_id' => $invitation->selected_background_id,
                    'selected_html_template' => $invitation->selected_html_template,
                    'text_color' => $invitation->text_color,
                    'details_color' => $invitation->details_color,
                    'text_positions' => $invitation->text_positions,
                    'custom_canvas_texts' => $invitation->custom_canvas_texts,
                ]
            );
        } else {
            // Delete main ceremony if details are removed
            Ceramonies::where('host_id', Auth::id())->where('is_main', true)->delete();
        }

        return redirect()->route('host.invitation.index')->with('Success', 'Invitation Updated Successfully');
    }

    public function livePreview(Request $request)
    {
        $hostId = Auth::guard('host')->id() ?? Auth::id();
        $template = $request->input('template') ?? $request->query('template');

        if (!$template || trim($template) === '') {
            return response('<div style="padding:40px; text-align:center; color:#888; font-family: sans-serif;">Please select a template from the dropdown above to preview.</div>', 200);
        }

        $invitation = Invitation::where('host_id', $hostId)->latest()->first();

        $overrides = $request->only([
            'bride_name',
            'groom_name',
            'bride_father_name',
            'bride_mother_name',
            'groom_father_name',
            'groom_mother_name',
            'wedding_date',
            'wedding_time',
            'venue_id',
            'selected_background_id',
            'text_color',
            'details_color',
        ]);

        $html = \App\Services\InvitationTemplateService::render(
            $template,
            (int) $hostId,
            $invitation,
            null,
            $overrides
        );

        if ($html === null) {
            return response("<div style='padding:30px; text-align:center; color:#dc3545; font-family: sans-serif;'><strong>Template Not Found:</strong> Could not resolve file path for <code>" . htmlspecialchars(ltrim($template, '/\\')) . "</code></div>", 200);
        }

        return response($html)->header('Content-Type', 'text/html');
    }
}
