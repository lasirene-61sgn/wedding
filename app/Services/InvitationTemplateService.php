<?php

namespace App\Services;

use App\Models\Albums;
use App\Models\Ceramonies;
use App\Models\CeramonyBackground;
use App\Models\GuestCategory;
use App\Models\GuestList;
use App\Models\HostFamilyDetails;
use App\Models\Invitation;
use App\Models\Pictures;
use App\Models\SaveDate;
use App\Models\VenueName;
use App\Models\Videos;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class InvitationTemplateService
{
    /**
     * Built-in invitation HTML templates supported by the themed renderer.
     */
    public const BUILTIN_TEMPLATES = [
        'happywed.html',
        'happywedtwo.html',
        'happywedsix.html',
        'happywedseven.html',
    ];

    /**
     * Render an invitation HTML template with full dynamic host data,
     * ceremonies, separate gallery sections (Photos, Albums, Videos),
     * and active Host Family Details.
     *
     * @param  string           $template   Template path or filename
     * @param  int              $hostId     Host ID
     * @param  Invitation|null  $invitation Host invitation record
     * @param  GuestList|null   $guest      Guest record (null for Host Preview)
     * @param  array            $overrides  Optional live-preview form overrides
     * @return string|null                  Rendered HTML, or null if file not found
     */
    public static function render(
        string $template,
        int $hostId,
        ?Invitation $invitation = null,
        ?GuestList $guest = null,
        array $overrides = [],
        bool $preferCustom = true
    ): ?string {
        $path = self::resolveTemplatePath($template, $hostId, $invitation, $preferCustom);
        if (!$path) {
            return null;
        }

        $html = file_get_contents($path);
        $basename = strtolower(basename($template));
        $isBuiltin = in_array($basename, self::BUILTIN_TEMPLATES, true);

        // Determine active theme key
        $themeKey = match ($basename) {
            'happywed.html' => 'lavender',
            'happywedtwo.html' => 'golden',
            'happywedsix.html' => 'saffron',
            'happywedseven.html' => 'botanical',
            default => 'golden',
        };

        // Ensure <base> tag points to app root so relative image paths always resolve
        $baseUrl = rtrim(url('/'), '/') . '/';
        if (preg_match('/<base\s+[^>]*href=["\'][^"\']*["\'][^>]*>/i', $html)) {
            $html = preg_replace('/<base\s+[^>]*href=["\'][^"\']*["\'][^>]*>/i', '<base href="' . $baseUrl . '">', $html, 1);
        } elseif (stripos($html, '<head>') !== false) {
            $html = preg_replace('/<head>/i', "<head>\n  <base href=\"{$baseUrl}\">", $html, 1);
        }

        // Core couple & invitation fields (overrides allowed for Host Live Preview)
        $bride = self::pickValue($overrides, 'bride_name', $invitation->bride_name ?? 'Bride Name');
        $groom = self::pickValue($overrides, 'groom_name', $invitation->groom_name ?? 'Groom Name');
        $brideFather = self::pickValue($overrides, 'bride_father_name', $invitation->bride_father_name ?? '');
        $brideMother = self::pickValue($overrides, 'bride_mother_name', $invitation->bride_mother_name ?? '');
        $groomFather = self::pickValue($overrides, 'groom_father_name', $invitation->groom_father_name ?? '');
        $groomMother = self::pickValue($overrides, 'groom_mother_name', $invitation->groom_mother_name ?? '');

        $rawDate = self::pickValue($overrides, 'wedding_date', $invitation->wedding_date ?? null);
        $date = !empty($rawDate) ? Carbon::parse($rawDate)->format('d F Y') : 'Date to be announced';
        $rawTime = self::pickValue($overrides, 'wedding_time', $invitation->wedding_time ?? null);
        $time = !empty($rawTime) ? self::formatTimeSafe($rawTime) : 'Time to be announced';

        // Main venue
        $venueId = self::pickValue($overrides, 'venue_id', $invitation->venue_id ?? null);
        $venueInfo = self::resolveVenue($venueId ? (int) $venueId : null);
        $venueName = $venueInfo['name'];
        $venueAddress = $venueInfo['address'];
        $venueMap = $venueInfo['map'];

        // Ceremonies (all for Host Preview, assigned only for Guest link)
        $ceremonies = self::loadCeremonies($hostId, $guest);

        // Gallery collections (ALL items uploaded in host panel, kept separate)
        $pictures = Pictures::where('host_id', $hostId)->latest()->get();
        $albums = Albums::where('host_id', $hostId)->latest()->get();
        $videos = Videos::where('host_id', $hostId)->latest()->get();

        // Host Family Details (only when 'Show on Guest Panel' / is_active is ON)
        $hfamily = HostFamilyDetails::where('host_id', $hostId)
            ->where('is_active', 1)
            ->latest()
            ->first();

        // Save The Date
        $saveDate = SaveDate::where('host_id', $hostId)->latest()->first();

        // Selected Background
        $bgId = self::pickValue($overrides, 'selected_background_id', $invitation->selected_background_id ?? null);
        $bgUrl = '';
        if ($bgId) {
            $bg = CeramonyBackground::find($bgId);
            if ($bg && !empty($bg->image_path)) {
                $bgUrl = asset('storage/' . $bg->image_path);
            }
        }

        // Guest placeholders
        $guestAddressing = 'Guest Name';
        $guestSide = '';
        $invitationType = '';
        if ($guest) {
            $guestAddressing = e($guest->guest_name);
            $guestCategory = GuestCategory::find($guest->category_id ?? null);
            if ($guestCategory) {
                $invitationType = ucfirst($guestCategory->group_type ?? '');
                if (($guestCategory->group_type ?? '') === 'couple') {
                    $guestAddressing .= ' &amp; Partner';
                } elseif (($guestCategory->group_type ?? '') === 'family') {
                    $guestAddressing .= ' &amp; Family';
                }
            }
            $rel = strtolower(trim($guest->relation ?? ''));
            if (str_contains($rel, 'bride')) {
                $guestSide = 'Bride Side';
            } elseif (str_contains($rel, 'groom')) {
                $guestSide = 'Groom Side';
            }
        }

        // Build target timestamp for live countdown timers
        $countdownTargetIso = self::resolveCountdownTarget($rawDate, $rawTime, $ceremonies);

        $brideInitial = !empty(trim($bride)) ? mb_strtoupper(mb_substr(trim($bride), 0, 1)) : 'B';
        $groomInitial = !empty(trim($groom)) ? mb_strtoupper(mb_substr(trim($groom), 0, 1)) : 'G';
        $hostPhone = trim($invitation->groom_number ?? $invitation->bride_number ?? '');

        $textColor = self::pickValue($overrides, 'text_color', $invitation->text_color ?? '#b02663');
        $detailsColor = self::pickValue($overrides, 'details_color', $invitation->details_color ?? '#2b4c5e');

        // 1. Replace standard demo couple names, parents, venue, family & lorem ipsum FIRST
        //    (so user-entered family/gallery content injected later is never accidentally modified)
        $html = self::replaceDemoText(
            $html,
            $bride,
            $groom,
            $brideFather,
            $brideMother,
            $groomFather,
            $groomMother,
            $date,
            $venueName,
            $venueAddress,
            $hostPhone,
            $brideInitial,
            $groomInitial,
            $basename
        );

        // 2. Build dynamic Family Details & Gallery themed HTML blocks (kept strictly separate)
        $familySectionHtml = self::buildFamilySectionHtml($hfamily, $themeKey);
        $gallerySectionHtml = self::buildGallerySectionHtml($pictures, $albums, $videos, $themeKey);

        // 3. Apply template-specific ceremony, countdown, family & gallery rendering
        if ($basename === 'happywed.html') {
            $html = self::renderHappyWedOne($html, $ceremonies, $venueInfo, $date, $time, $countdownTargetIso, $familySectionHtml, $gallerySectionHtml);
        } elseif ($basename === 'happywedtwo.html') {
            $html = self::renderHappyWedTwo($html, $ceremonies, $venueInfo, $date, $time, $countdownTargetIso, $bride, $groom, $hfamily, $familySectionHtml, $gallerySectionHtml);
        } elseif ($basename === 'happywedsix.html') {
            $html = self::renderHappyWedSix($html, $ceremonies, $venueInfo, $date, $time, $bride, $groom, $hostPhone, $familySectionHtml, $gallerySectionHtml, $guest !== null);
        } elseif ($basename === 'happywedseven.html') {
            $html = self::renderHappyWedSeven($html, $ceremonies, $venueInfo, $date, $time, $bride, $groom, $brideFather, $brideMother, $groomFather, $groomMother, $familySectionHtml, $gallerySectionHtml);
        } else {
            // Generic / custom uploaded HTML template support
            $html = self::renderCustomTemplatePlaceholders(
                $html,
                $ceremonies,
                $venueInfo,
                $pictures,
                $albums,
                $videos,
                $saveDate,
                $familySectionHtml,
                $gallerySectionHtml
            );
        }

        // 4. Replace any remaining scalar placeholders
        $replacements = [
            '[GUEST_NAME]'        => $guest ? '<span class="guest-name-highlight" style="font-weight:bold;color:inherit;">' . $guestAddressing . '</span>' : 'Guest Name',
            '[GUEST_SIDE]'        => e($guestSide ?: 'Guest Side'),
            '[INVITATION_TYPE]'   => e($invitationType ?: 'Invitation Type'),
            '[BRIDE_NAME]'        => e($bride),
            '[GROOM_NAME]'        => e($groom),
            '[BRIDE_INITIAL]'     => e($brideInitial),
            '[GROOM_INITIAL]'     => e($groomInitial),
            '[BRIDE_FATHER_NAME]' => e($brideFather),
            '[BRIDE_MOTHER_NAME]' => e($brideMother),
            '[GROOM_FATHER_NAME]' => e($groomFather),
            '[GROOM_MOTHER_NAME]' => e($groomMother),
            '[WEDDING_DATE]'      => e($date),
            '[WEDDING_TIME]'      => e($time),
            '[VENUE_NAME]'        => e($venueName),
            '[VENUE_ADDRESS]'     => e($venueAddress),
            '[VENUE_MAP_URL]'     => e($venueMap),
            '[BACKGROUND_IMAGE]'  => e($bgUrl),
            '[TITLE_COLOR]'       => e($textColor),
            '[DETAILS_COLOR]'     => e($detailsColor),
            '[FAMILY_DETAILS]'    => $familySectionHtml,
            '[GALLERY_SECTION]'   => $gallerySectionHtml,
            '[SAVE_THE_DATE]'     => self::buildSaveDateHtml($saveDate),
        ];

        $html = str_replace(array_keys($replacements), array_values($replacements), $html);

        // 5. Inject shared Lightbox & Album viewer modal assets once if gallery has photos or albums
        if ($pictures->count() > 0 || $albums->count() > 0) {
            $lightboxAssets = self::buildLightboxAssets($themeKey);
            if (stripos($html, '</body>') !== false) {
                $html = preg_replace('/<\/body>/i', $lightboxAssets . "\n</body>", $html, 1);
            } else {
                $html .= $lightboxAssets;
            }
        }

        // 6. Clean up any unrendered placeholder tokens in built-in templates
        if ($isBuiltin) {
            $html = str_replace(
                ['<!-- DYNAMIC_FAMILY_SLOT -->', '<!-- DYNAMIC_GALLERY_SLOT -->'],
                '',
                $html
            );
        }

        return $html;
    }

    /**
     * Resolve template file path safely across public, uploads, and base directories.
     */
    public static function resolveTemplatePath(
        string $template,
        int $hostId,
        ?Invitation $invitation = null,
        bool $preferCustom = true
    ): ?string
    {
        $cleanTemplate = ltrim($template, '/\\');
        $possiblePaths = [
            public_path($cleanTemplate),
            public_path('uploads/' . $cleanTemplate),
            public_path('uploads/host_templates/' . basename($cleanTemplate)),
            storage_path('app/public/' . $cleanTemplate),
            base_path($cleanTemplate),
            base_path('invitation/' . basename($cleanTemplate)),
            public_path('invitation/' . basename($cleanTemplate)),
        ];

        if ($preferCustom && $invitation && $template === $invitation->selected_html_template) {
            $customFilename = "host_{$hostId}_inv_{$invitation->id}.html";
            $customFilepath = public_path('uploads/host_templates/' . $customFilename);
            if (file_exists($customFilepath)) {
                array_unshift($possiblePaths, $customFilepath);
            }
        }

        foreach ($possiblePaths as $p) {
            if (file_exists($p) && is_file($p)) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Load ceremonies ordered chronologically.
     * For guest view, filter to ceremonies assigned to that guest.
     */
    protected static function loadCeremonies(int $hostId, ?GuestList $guest = null): Collection
    {
        $query = Ceramonies::with('venue')
            ->where('host_id', $hostId)
            ->orderBy('ceramony_date', 'asc')
            ->orderBy('ceramony_time', 'asc')
            ->orderBy('id', 'asc');

        $all = $query->get();

        if (!$guest) {
            return $all;
        }

        // Guest view: match assigned ceremony names (trimmed, case-insensitive)
        $assignedRaw = trim($guest->assigned_ceremonies ?? '');
        if ($assignedRaw !== '') {
            $assignedNames = collect(explode(',', $assignedRaw))
                ->map(fn ($n) => mb_strtolower(trim($n)))
                ->filter()
                ->values()
                ->toArray();

            if (!empty($assignedNames)) {
                $filtered = $all->filter(function ($c) use ($assignedNames) {
                    return in_array(mb_strtolower(trim($c->ceramony_name ?? '')), $assignedNames, true);
                })->values();

                if ($filtered->count() > 0) {
                    return $filtered;
                }
            }
        }

        // Fallback: check guest's assigned category ceremony_ids
        if (!empty($guest->category_id)) {
            $category = GuestCategory::find($guest->category_id);
            if ($category && is_array($category->ceremony_ids)) {
                $ids = collect($category->ceremony_ids)
                    ->map(fn ($item) => is_array($item) ? ($item['id'] ?? null) : $item)
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->toArray();

                if (!empty($ids)) {
                    return $all->whereIn('id', $ids)->values();
                }
            }
        }

        // Fallback: single ceramony_id column
        if (!empty($guest->ceramony_id)) {
            return $all->where('id', (int) $guest->ceramony_id)->values();
        }

        return collect();
    }

    /**
     * Resolve venue info array for a venue_id.
     */
    protected static function resolveVenue(?int $venueId): array
    {
        $info = [
            'name' => 'Venue to be announced',
            'address' => '',
            'map' => '',
        ];

        if (!$venueId) {
            return $info;
        }

        $venue = VenueName::find($venueId);
        if (!$venue) {
            return $info;
        }

        $info['name'] = $venue->venue_name ?: 'Venue to be announced';
        $info['address'] = trim(implode(', ', array_filter([
            $venue->venue_address ?? '',
            $venue->district ?? '',
            $venue->state ?? '',
        ])));
        $info['map'] = $venue->location_map ?? '';

        return $info;
    }

    /**
     * Resolve venue info for a specific ceremony (falling back to invitation main venue).
     */
    protected static function resolveCeremonyVenue(Ceramonies $c, array $fallbackVenue): array
    {
        if ($c->venue) {
            $addr = trim(implode(', ', array_filter([
                $c->venue->venue_address ?? '',
                $c->venue->district ?? '',
                $c->venue->state ?? '',
            ])));
            return [
                'name' => $c->venue->venue_name ?: $fallbackVenue['name'],
                'address' => $addr ?: $fallbackVenue['address'],
                'map' => $c->venue->location_map ?? $fallbackVenue['map'],
            ];
        }

        return $fallbackVenue;
    }

    protected static function formatTimeSafe(?string $rawTime): string
    {
        if (empty($rawTime)) {
            return '';
        }
        try {
            return Carbon::parse($rawTime)->format('h:i A');
        } catch (\Throwable $e) {
            return $rawTime;
        }
    }

    protected static function pickValue(array $overrides, string $key, $default)
    {
        if (array_key_exists($key, $overrides) && $overrides[$key] !== null && $overrides[$key] !== '') {
            return $overrides[$key];
        }
        return $default;
    }

    protected static function resolveCountdownTarget(?string $rawDate, ?string $rawTime, Collection $ceremonies): ?string
    {
        $candidateDate = $rawDate;
        $candidateTime = $rawTime;

        if (empty($candidateDate)) {
            $firstDated = $ceremonies->first(fn ($c) => !empty($c->ceramony_date));
            if ($firstDated) {
                $candidateDate = $firstDated->ceramony_date;
                $candidateTime = $firstDated->ceramony_time;
            }
        }

        if (empty($candidateDate)) {
            return null;
        }

        try {
            $dt = Carbon::parse($candidateDate);
            if (!empty($candidateTime)) {
                $t = Carbon::parse($candidateTime);
                $dt->setTime($t->hour, $t->minute, $t->second);
            } else {
                $dt->setTime(10, 0, 0);
            }
            return $dt->toIso8601String();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Replace hardcoded demo names, parents, venues, family names, phone numbers & dummy copy.
     */
    protected static function replaceDemoText(
        string $html,
        string $bride,
        string $groom,
        string $brideFather,
        string $brideMother,
        string $groomFather,
        string $groomMother,
        string $date,
        string $venueName,
        string $venueAddress,
        string $hostPhone,
        string $brideInitial,
        string $groomInitial,
        string $basename
    ): string {
        $brideEsc = e($bride);
        $groomEsc = e($groom);
        $coupleAmp = $brideEsc . ' &amp; ' . $groomEsc;
        $couplePlain = $bride . ' & ' . $groom;
        $venueFull = e($venueName . ($venueAddress ? ', ' . $venueAddress : ''));

        $legacyMap = [
            'Mohit &amp; Preksha' => $coupleAmp,
            'Mohit & Preksha' => $couplePlain,
            'Karan <span class="amp">&amp;</span> Simran' => $coupleAmp,
            'Karan &amp; Simran' => $coupleAmp,
            'Karan & Simran' => $couplePlain,
            'Aarav &amp; Ananya' => $coupleAmp,
            'Aarav & Ananya' => $couplePlain,
            'Parminder Kaur &amp; Raj Kumar' => $coupleAmp,
            'Parminder Kaur & Raj Kumar' => $couplePlain,
            'Parminder Kaur' => $brideEsc,
            'Raj Kumar' => $groomEsc,
            'Parminder &amp; Raj' => $coupleAmp,
            'Parminder & Raj' => $couplePlain,
            'Arjun &amp; Diya' => $coupleAmp,
            'Arjun & Diya' => $couplePlain,
            'Arjun-and-Diya-Wedding.ics' => 'wedding-invitation.ics',
            'The Royal Palace &amp; Orchards, Jaipur' => $venueFull,
            'The Royal Palace &amp; Orchards' => e($venueName),
            'The Royal Palace & Orchards' => e($venueName),
            'November 14 – 16 • Royal Palace Grounds' => e($date) . ' • ' . e($venueName),
        ];

        $html = str_replace(array_keys($legacyMap), array_values($legacyMap), $html);

        // Word-boundary replacement for standalone demo first names (safe against breaking tags/attrs)
        $html = preg_replace('/>\s*Mohit\s*</u', '>' . $groomEsc . '<', $html);
        $html = preg_replace('/>\s*Preksha\s*</u', '>' . $brideEsc . '<', $html);
        $html = preg_replace('/(<span[^>]*>\s*)&amp;\s*Preksha(\s*<\/span>)/u', '$1&amp; ' . $brideEsc . '$2', $html);
        $html = preg_replace('/\bMohit<br\s*\/?>/u', $groomEsc . '<br/>', $html);
        $html = preg_replace('/\bArjun\b(?=\s*&amp;|\s+and\b)/u', $groomEsc, $html);
        $html = preg_replace('/(?<=&amp;\s)\bDiya\b/u', $brideEsc, $html);

        // Parent lines
        $groomParentsText = trim(($groomMother ? 'Smt. ' . $groomMother : '') . ($groomMother && $groomFather ? ' & ' : '') . ($groomFather ? 'Shri ' . $groomFather : ''));
        $brideParentsText = trim(($brideMother ? 'Smt. ' . $brideMother : '') . ($brideMother && $brideFather ? ' & ' : '') . ($brideFather ? 'Shri ' . $brideFather : ''));
        $groomParentsP = $groomParentsText ? '<p>(S/o ' . e($groomParentsText) . ')</p>' : '';
        $brideParentsP = $brideParentsText ? '<p>(D/o ' . e($brideParentsText) . ')</p>' : '';

        // happywed.html two-paragraph parent blocks
        $pPattern = '/<p>\s*\(G\s*S\/o\s*Lt\.\s*Smt\.\s*Gattu\s*Devi.*?\)<\/p>\s*<p>\s*\(S\/o\s*Smt\.\s*Saroj\s*Devi.*?\)<\/p>/si';
        $html = preg_replace($pPattern, $groomParentsP, $html, 1);
        $html = preg_replace($pPattern, $brideParentsP, $html, 1);

        // happywedtwo.html <br>-separated parent lines
        $brPattern = '/\(G\s*S\/o\s*Lt\.\s*Smt\.\s*Gattu\s*Devi.*?\)<br\s*\/?>\s*\(S\/o\s*Smt\.\s*Saroj\s*Devi.*?\)/si';
        $html = preg_replace($brPattern, $groomParentsText ? '(S/o ' . e($groomParentsText) . ')' : '', $html, 1);
        $html = preg_replace($brPattern, $brideParentsText ? '(D/o ' . e($brideParentsText) . ')' : '', $html, 1);

        // Clean demo family names and phone numbers
        $displayPhone = $hostPhone ?: '+91 98765 43210';
        $familyTitle = $brideEsc . ' &amp; ' . $groomEsc . ' Families';
        $familyMap = [
            'Gaget singh dudheria &amp; Family' => $familyTitle,
            'Gaget singh dudheria & Family' => $bride . ' & ' . $groom . ' Families',
            'Jagat Singh Dudheria &amp; Family' => $familyTitle,
            'Jagat Singh Dudheria & Family' => $bride . ' & ' . $groom . ' Families',
            'All Bali Family' => $familyTitle,
            'Jagat Dudheria - +91 52125 55456' => $groomEsc . ' Family - ' . e($displayPhone),
            'Jagat Dudheria' => $groomEsc . ' Family',
            'Chatur Dudheria' => $brideEsc . ' Family',
            'Dudheria &amp; Kothari Families, Relatives &amp; Near and Dear Friends' => $familyTitle . ', Relatives &amp; Near and Dear Friends',
            'Dudheria & Kothari Families, Relatives & Near and Dear Friends' => $bride . ' & ' . $groom . ' Families, Relatives & Near and Dear Friends',
            '+91 52125 55456' => e($displayPhone),
            '+91 92723 93496' => e($displayPhone),
            '+91 92723 93497' => e($displayPhone),
            '7692927722' => e($displayPhone),
            '9878651034' => e($displayPhone),
        ];
        $html = str_replace(array_keys($familyMap), array_values($familyMap), $html);

        // Dummy Lorem Ipsum copy
        $warmInvite = 'We cordially invite you and your family to join us in celebrating our wedding festivities and shower your gracious blessings upon us.';
        $html = str_replace([
            "Lorem Ipsum is simply dummy text of the printing and typesetting industry. Lorem Ipsum has been the industry's standard dummy text ever since the 1500s,",
            "Lorem Ipsum is simply dummy text of the printing and typesetting industry.",
        ], $warmInvite, $html);

        // Update monogram initials in happywedsix.html (P & R -> Bride & Groom initials)
        if ($basename === 'happywedsix.html') {
            $html = preg_replace(
                '/(<text[^>]*x="64"[^>]*>)P(<\/text>)/',
                '$1' . e($brideInitial) . '$2',
                $html
            );
            $html = preg_replace(
                '/(<text[^>]*x="136"[^>]*>)R(<\/text>)/',
                '$1' . e($groomInitial) . '$2',
                $html
            );
        }

        // Update document title
        $html = preg_replace(
            '/<title>.*?<\/title>/si',
            '<title>' . $coupleAmp . ' - Wedding Invitation</title>',
            $html,
            1
        );

        return $html;
    }

    /**
     * Render happywed.html (Floral Elegance - Lavender).
     */
    protected static function renderHappyWedOne(
        string $html,
        Collection $ceremonies,
        array $mainVenue,
        string $date,
        string $time,
        ?string $countdownTargetIso,
        string $familySectionHtml,
        string $gallerySectionHtml
    ): string {
        $events = [];
        foreach ($ceremonies as $c) {
            $cVenue = self::resolveCeremonyVenue($c, $mainVenue);
            $cDate = $c->ceramony_date ? Carbon::parse($c->ceramony_date)->format('F d, Y') : $date;
            $cTime = $c->ceramony_time ? self::formatTimeSafe($c->ceramony_time) : $time;
            $cImage = !empty($c->ceramony_image) ? asset('storage/' . $c->ceramony_image) : '';

            $events[] = [
                'title' => $c->ceramony_name,
                'date' => trim($cDate . ($cTime ? ' | ' . $cTime : '')),
                'venue' => e($cVenue['name']) . ($cVenue['address'] ? ',<br/>' . e($cVenue['address']) : ''),
                'mapUrl' => $cVenue['map'] ?? '',
                'image' => $cImage,
                'dressCode' => 'Traditional Festive Formal. We warmly look forward to celebrating with you!',
            ];
        }

        if (!empty($events)) {
            $json = json_encode($events, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
            $html = preg_replace_callback(
                '/const\s+events\s*=\s*\[\s*\{.*?\}\s*\];/s',
                static fn () => 'const events = ' . $json . ';',
                $html,
                1
            );

            $first = $events[0];
            $html = preg_replace('/(<h3\s+id="eventTitle"[^>]*>).*?(<\/h3>)/s', '$1' . e($first['title']) . '$2', $html, 1);
            $html = preg_replace('/(<span\s+id="eventDate"[^>]*>).*?(<\/span>)/s', '$1' . e($first['date']) . '$2', $html, 1);
            $html = preg_replace('/(<span\s+id="eventVenue"[^>]*>).*?(<\/span>)/s', '$1' . $first['venue'] . '$2', $html, 1);

            // Build dynamic dots & clickable ceremony pill strip matching Lavender theme
            $dotsHtml = '';
            foreach ($events as $idx => $ev) {
                $cls = $idx === 0
                    ? 'w-2.5 h-2 rounded-full bg-[#8e37b8] transition-all cursor-pointer border-0 p-0'
                    : 'w-1.5 h-1.5 rounded-full bg-purple-300 transition-all cursor-pointer border-0 p-0';
                $dotsHtml .= '<button type="button" data-event-idx="' . $idx . '" aria-label="' . e($ev['title']) . '" class="' . $cls . '"></button>';
            }
            $html = preg_replace(
                '/(<div[^>]*id="carouselDots"[^>]*>).*?(<\/div>)/s',
                '$1' . $dotsHtml . '$2',
                $html,
                1
            );

            // Add ceremony quick-selector pills right below dots so ALL ceremonies are visible at a glance
            if (count($events) > 1) {
                $pillsHtml = '<div id="ceremonyPillsList" class="flex flex-wrap justify-center gap-1.5 mt-3">';
                foreach ($events as $idx => $ev) {
                    $activeStyle = $idx === 0
                        ? 'background:#8e37b8;color:#fff;border-color:#8e37b8;'
                        : 'background:rgba(255,255,255,0.85);color:#6b2a8f;border-color:#d8b4fe;';
                    $pillsHtml .= '<button type="button" data-ceremony-pill="' . $idx . '" style="' . $activeStyle . 'border-width:1px;border-style:solid;border-radius:999px;padding:4px 10px;font-size:10px;font-weight:600;cursor:pointer;transition:all 0.2s;">' . e($ev['title']) . '</button>';
                }
                $pillsHtml .= '</div>';

                $html = preg_replace(
                    '/(<div[^>]*id="carouselDots"[^>]*>.*?<\/div>)/s',
                    '$1' . "\n      " . $pillsHtml,
                    $html,
                    1
                );
            }

            // Show ceremony image neatly inside the left column of the card if any ceremony has an image uploaded
            $hasAnyImage = collect($events)->contains(fn ($ev) => !empty($ev['image']));
            if ($hasAnyImage) {
                $firstHasImg = !empty($first['image']);
                $imgStyle = $firstHasImg ? 'display:block;' : 'display:none;';
                $svgStyle = $firstHasImg ? 'display:none;' : 'display:block;';
                $imgHtml = '<img id="dynamicCeremonyImg" src="' . e($first['image'] ?? '') . '" alt="' . e($first['title']) . '" class="w-32 h-36 sm:w-36 sm:h-40 object-cover rounded-2xl shadow-md border-2 border-purple-200" style="' . $imgStyle . '">';
                $html = preg_replace(
                    '/(<div\s+class="[^"]*\bcouple-anim\b[^"]*"[^>]*>)/s',
                    '$1' . $imgHtml . '<div id="defaultCoupleSvg" style="' . $svgStyle . '">',
                    $html,
                    1
                );
                $html = preg_replace(
                    '/(<\/svg>\s*)(<\/div>\s*<!--\s*Right Column:)/s',
                    '$1</div>$2',
                    $html,
                    1
                );
            }

            // Upgrade JS dot + pill + image sync inside initCarousel()
            $extraJs = <<<'JS'
          const pills = document.querySelectorAll('[data-ceremony-pill]');
          pills.forEach((pill, pIdx) => {
            if (pIdx === index) {
              pill.style.background = '#8e37b8';
              pill.style.color = '#fff';
              pill.style.borderColor = '#8e37b8';
            } else {
              pill.style.background = 'rgba(255,255,255,0.85)';
              pill.style.color = '#6b2a8f';
              pill.style.borderColor = '#d8b4fe';
            }
          });
          const dynImg = document.getElementById('dynamicCeremonyImg');
          const defSvg = document.getElementById('defaultCoupleSvg');
          if (dynImg && ev.image) {
            dynImg.src = ev.image;
            dynImg.alt = ev.title;
            dynImg.style.display = 'block';
            if (defSvg) defSvg.style.display = 'none';
          } else if (dynImg) {
            dynImg.style.display = 'none';
            if (defSvg) defSvg.style.display = 'block';
          }
JS;
            $html = preg_replace(
                '/(cardContainer\.style\.opacity\s*=\s*\'1\';)/',
                $extraJs . "\n          $1",
                $html,
                1
            );

            // Wire click listeners for dots & pills
            $bindJs = <<<'JS'
      document.querySelectorAll('#carouselDots [data-event-idx], [data-ceremony-pill]').forEach((el) => {
        el.addEventListener('click', () => {
          const targetIdx = parseInt(el.getAttribute('data-event-idx') ?? el.getAttribute('data-ceremony-pill'), 10);
          if (!isNaN(targetIdx)) {
            currentIndex = targetIdx;
            renderEvent(currentIndex);
          }
        });
      });
JS;
            $html = preg_replace(
                '/(nextBtn\.addEventListener\(\'click\',[\s\S]*?\}\);)/',
                "$1\n" . $bindJs,
                $html,
                1
            );

            // Update dot class toggle so it handles active width nicely
            $html = str_replace(
                "dot.className = 'w-2 h-2 rounded-full bg-[#8e37b8] transition-all';",
                "dot.className = 'w-2.5 h-2 rounded-full bg-[#8e37b8] transition-all cursor-pointer border-0 p-0';",
                $html
            );
            $html = str_replace(
                "dot.className = 'w-1.5 h-1.5 rounded-full bg-purple-300 transition-all';",
                "dot.className = 'w-1.5 h-1.5 rounded-full bg-purple-300 transition-all cursor-pointer border-0 p-0';",
                $html
            );
        } else {
            // No ceremonies added yet: show clean message instead of demo Sangeet
            $emptyCard = '<div class="text-center py-6 px-4 text-xs text-[#6b2a8f] bg-white/80 rounded-2xl border border-purple-200 shadow-sm">Wedding ceremonies schedule will be updated shortly.</div>';
            $html = preg_replace(
                '/<section class="relative z-10 mt-12 [^"]*reveal-scale">\s*<!-- Decorative subtle floral sprigs.*?<\/section>/s',
                '<section class="relative z-10 mt-10 px-6">' . $emptyCard . '</section>',
                $html,
                1
            );
        }

        // Update countdown target date if available
        if ($countdownTargetIso) {
            $html = preg_replace(
                '/let totalSeconds =[\s\S]*?46;/',
                'const _targetMs = new Date(' . json_encode($countdownTargetIso) . ').getTime(); let totalSeconds = Math.max(0, Math.floor((_targetMs - Date.now()) / 1000));',
                $html,
                1
            );
        }

        // Inject Family Details & Gallery sections right before <footer> (inside <main>)
        $extras = $familySectionHtml . $gallerySectionHtml;
        if ($extras !== '') {
            if (str_contains($html, '<!-- DYNAMIC_FAMILY_SLOT -->') || str_contains($html, '<!-- DYNAMIC_GALLERY_SLOT -->')) {
                $html = str_replace('<!-- DYNAMIC_FAMILY_SLOT -->', $familySectionHtml, $html);
                $html = str_replace('<!-- DYNAMIC_GALLERY_SLOT -->', $gallerySectionHtml, $html);
            } elseif (preg_match('/<footer\b/i', $html)) {
                $html = preg_replace('/(<footer\b)/i', $extras . "\n    $1", $html, 1);
            }
        }

        return $html;
    }

    /**
     * Render happywedtwo.html (Golden Classic - Mughal Art).
     */
    protected static function renderHappyWedTwo(
        string $html,
        Collection $ceremonies,
        array $mainVenue,
        string $date,
        string $time,
        ?string $countdownTargetIso,
        string $bride,
        string $groom,
        ?HostFamilyDetails $hfamily,
        string $familySectionHtml,
        string $gallerySectionHtml
    ): string {
        $events = [];
        foreach ($ceremonies as $idx => $c) {
            $cVenue = self::resolveCeremonyVenue($c, $mainVenue);
            $cDate = $c->ceramony_date ? Carbon::parse($c->ceramony_date)->format('F d, Y') : $date;
            $cTime = $c->ceramony_time ? self::formatTimeSafe($c->ceramony_time) : $time;
            $cImage = !empty($c->ceramony_image) ? asset('storage/' . $c->ceramony_image) : '';

            $events[] = [
                'title' => $c->ceramony_name,
                'datetime' => trim($cDate . ($cTime ? ' | ' . $cTime : '')),
                'venue' => e($cVenue['name']) . ($cVenue['address'] ? ',<br>' . e($cVenue['address']) : ''),
                'image' => $cImage,
                'inviteCode' => 'CEREMONY-' . ($idx + 1),
            ];
        }

        if (!empty($events)) {
            $json = json_encode($events, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
            $html = preg_replace('/const\s+WEDDING_EVENTS\s*=\s*\[\s*\{.*?\}\s*\];/s', 'const WEDDING_EVENTS = ' . $json . ';', $html, 1);

            $first = $events[0];
            $html = preg_replace('/(<h3\s+id="event-title"[^>]*>).*?(<\/h3>)/s', '$1' . e($first['title']) . '$2', $html, 1);
            $html = preg_replace('/(<span\s+id="event-datetime"[^>]*>).*?(<\/span>)/s', '$1' . e($first['datetime']) . '$2', $html, 1);
            $html = preg_replace('/(<span\s+id="event-venue"[^>]*>).*?(<\/span>)/s', '$1' . $first['venue'] . '$2', $html, 1);

            // Dynamic event dots matching ceremonies count
            $dotsHtml = '';
            foreach ($events as $idx => $ev) {
                $cls = $idx === 0
                    ? 'w-4 h-2 rounded-full bg-royal-gold transition-all cursor-pointer border-0 p-0'
                    : 'w-2 h-2 rounded-full bg-royal-gold/30 transition-all cursor-pointer border-0 p-0';
                $dotsHtml .= '<button type="button" data-event2-idx="' . $idx . '" aria-label="' . e($ev['title']) . '" class="' . $cls . '"></button>';
            }
            $html = preg_replace(
                '/(<div[^>]*id="event-dots"[^>]*>).*?(<\/div>)/s',
                '$1' . $dotsHtml . '$2',
                $html,
                1
            );

            // Add ceremony quick-selector pills right below dots
            if (count($events) > 1) {
                $pillsHtml = '<div id="event2-pills" class="flex flex-wrap justify-center gap-1.5 mt-3 px-2">';
                foreach ($events as $idx => $ev) {
                    $activeStyle = $idx === 0
                        ? 'background:#846b38;color:#fff;border-color:#846b38;'
                        : 'background:rgba(255,255,255,0.75);color:#5f460e;border-color:#c2a661;';
                    $pillsHtml .= '<button type="button" data-event2-pill="' . $idx . '" style="' . $activeStyle . 'border-width:1px;border-style:solid;border-radius:999px;padding:4px 10px;font-size:10px;font-weight:600;cursor:pointer;transition:all 0.2s;">' . e($ev['title']) . '</button>';
                }
                $pillsHtml .= '</div>';

                $html = preg_replace(
                    '/(<div[^>]*id="event-dots"[^>]*>.*?<\/div>)/s',
                    '$1' . "\n      " . $pillsHtml,
                    $html,
                    1
                );
            }

            // Show ceremony image nicely if any ceremony has an image uploaded
            $hasAnyImageTwo = collect($events)->contains(fn ($ev) => !empty($ev['image']));
            if ($hasAnyImageTwo) {
                $firstHasImgTwo = !empty($first['image']);
                $imgStyleTwo = $firstHasImgTwo ? 'display:block;' : 'display:none;';
                $svgStyleTwo = $firstHasImgTwo ? 'display:none;' : 'display:block;';
                $html = preg_replace(
                    '/(<img\s+data-asset="couple-illustration"[^>]*>)/s',
                    '<img id="dynamic-ceremony2-img" src="' . e($first['image'] ?? '') . '" alt="' . e($first['title']) . '" class="w-full max-h-[200px] sm:max-h-[220px] object-cover rounded-2xl shadow-md border-2 border-royal-lightgold" style="' . $imgStyleTwo . '">$1',
                    $html,
                    1
                );
                $html = preg_replace(
                    '/(<img\s+data-asset="couple-illustration")/',
                    '$1 id="default-couple2-img" style="' . $svgStyleTwo . '"',
                    $html,
                    1
                );
            }

            // Update dots querySelector from 'span' to 'button'
            $html = str_replace(
                "const dots = document.querySelectorAll('#event-dots span');",
                "const dots = document.querySelectorAll('#event-dots button');",
                $html
            );
            $html = str_replace(
                "'w-4 h-2 rounded-full bg-royal-gold transition-all'",
                "'w-4 h-2 rounded-full bg-royal-gold transition-all cursor-pointer border-0 p-0'",
                $html
            );
            $html = str_replace(
                "'w-2 h-2 rounded-full bg-royal-gold/30 transition-all'",
                "'w-2 h-2 rounded-full bg-royal-gold/30 transition-all cursor-pointer border-0 p-0'",
                $html
            );

            $extraJs = <<<'JS'
        document.querySelectorAll('[data-event2-pill]').forEach((pill, pIdx) => {
          if (pIdx === index) {
            pill.style.background = '#846b38';
            pill.style.color = '#fff';
            pill.style.borderColor = '#846b38';
          } else {
            pill.style.background = 'rgba(255,255,255,0.75)';
            pill.style.color = '#5f460e';
            pill.style.borderColor = '#c2a661';
          }
        });
        const dImg2 = document.getElementById('dynamic-ceremony2-img');
        const cImg2 = document.getElementById('default-couple2-img');
        if (dImg2 && ev.image) {
          dImg2.src = ev.image;
          dImg2.alt = ev.title;
          dImg2.style.display = 'block';
          if (cImg2) cImg2.style.display = 'none';
        } else if (dImg2) {
          dImg2.style.display = 'none';
          if (cImg2) cImg2.style.display = 'block';
        }
JS;
            $html = preg_replace(
                '/(card\.style\.opacity\s*=\s*\'1\';)/',
                $extraJs . "\n        $1",
                $html,
                1
            );

            $bindJs = <<<'JS'
      document.querySelectorAll('#event-dots [data-event2-idx], [data-event2-pill]').forEach((el) => {
        el.addEventListener('click', () => {
          const targetIdx = parseInt(el.getAttribute('data-event2-idx') ?? el.getAttribute('data-event2-pill'), 10);
          if (!isNaN(targetIdx)) {
            currentEventIndex = targetIdx;
            renderEventSlide(currentEventIndex);
          }
        });
      });
JS;
            $html = preg_replace(
                '/(document\.getElementById\(\'next-event-btn\'\)\.addEventListener\([\s\S]*?\}\);)/',
                "$1\n" . $bindJs,
                $html,
                1
            );
        } else {
            $emptyBox = '<div style="max-width:440px;margin:0 auto;padding:24px 16px;text-align:center;background:rgba(255,255,255,0.75);border:1px solid #c2a661;border-radius:16px;color:#5f460e;font-size:12px;">Wedding ceremonies schedule will be updated shortly.</div>';
            $html = preg_replace(
                '/<!-- =+[\s\S]*?SECTION 4: INTERACTIVE EVENTS SLIDER[\s\S]*?<\/section>/s',
                '<section class="relative py-8 px-4">' . $emptyBox . '</section>',
                $html,
                1
            );
        }

        // Update compliments slider with host couple names
        $compliments = [
            "{$bride} & {$groom} Families, Relatives & Near and Dear Friends eagerly await your gracious presence to bless the newlyweds.",
            "With warm regards from all elders, cousins & loved ones — Your presence is our greatest blessing on this joyous celebration!",
        ];
        if ($hfamily && !empty($hfamily->textseven)) {
            $compliments[] = strip_tags($hfamily->textseven);
        }
        $html = preg_replace(
            '/const\s+COMPLIMENTS_LIST\s*=\s*\[.*?\];/s',
            'const COMPLIMENTS_LIST = ' . json_encode($compliments, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) . ';',
            $html,
            1
        );
        $html = preg_replace(
            '/(<p\s+id="compliments-text"[^>]*>).*?(<\/p>)/s',
            '$1' . e($compliments[0]) . '$2',
            $html,
            1
        );

        // Update countdown target date
        if ($countdownTargetIso) {
            $html = preg_replace(
                '/const\s+initialOffsetMs\s*=[\s\S]*?const\s+targetTime\s*=\s*Date\.now\(\)\s*\+\s*initialOffsetMs;/',
                'const targetTime = new Date(' . json_encode($countdownTargetIso) . ').getTime();',
                $html,
                1
            );
        }

        // Inject Family Details & Gallery sections cleanly before <footer>
        $extras = $familySectionHtml . $gallerySectionHtml;
        if ($extras !== '') {
            if (str_contains($html, '<!-- DYNAMIC_FAMILY_SLOT -->') || str_contains($html, '<!-- DYNAMIC_GALLERY_SLOT -->')) {
                $html = str_replace('<!-- DYNAMIC_FAMILY_SLOT -->', $familySectionHtml, $html);
                $html = str_replace('<!-- DYNAMIC_GALLERY_SLOT -->', $gallerySectionHtml, $html);
            } elseif (preg_match('/<footer\b/i', $html)) {
                $html = preg_replace('/(<footer\b)/i', $extras . "\n    $1", $html, 1);
            }
        }

        return $html;
    }

    /**
     * Render happywedsix.html (Royal Saffron - Traditional).
     * Replaces hardcoded Day 1 / Day 2 sections with dynamic date-grouped ceremony sections!
     */
    protected static function renderHappyWedSix(
        string $html,
        Collection $ceremonies,
        array $mainVenue,
        string $date,
        string $time,
        string $bride,
        string $groom,
        string $hostPhone,
        string $familySectionHtml,
        string $gallerySectionHtml,
        bool $isGuestView
    ): string {
        // Group ceremonies chronologically by date
        $grouped = $ceremonies->groupBy(function ($c) {
            return !empty($c->ceramony_date) ? Carbon::parse($c->ceramony_date)->format('Y-m-d') : 'TBD';
        });

        $dynamicSectionsHtml = '';
        $navLinksHtml = '<a href="#section1" class="nav-pill active">Cover</a>';
        $dayNum = 1;

        if ($grouped->isEmpty()) {
            $dynamicSectionsHtml .= '
    <section class="invite-section" id="ceremony-empty">
      <img src="images/happywedsix/Group-2.png" alt="Floral Motif" class="side-flower-left" style="top: 80px;" />
      <img src="images/happywedsix/Group-3.png" alt="Floral Motif" class="side-flower-right" style="top: 120px;" />
      <div class="date-header-group">
        <div class="date-prefix">Wedding Programme</div>
        <div class="date-primary" style="font-size:26px;">Coming Soon</div>
      </div>
      <div class="timeline-container">
        <div class="timeline-item">
          <div class="timeline-title">Ceremonies Schedule</div>
          <div class="timeline-time">Details will be announced shortly</div>
        </div>
      </div>
    </section>';
        } else {
            foreach ($grouped as $dateKey => $dayCeremonies) {
                $secId = 'ceremony-day-' . $dayNum;
                if ($dateKey !== 'TBD') {
                    $dt = Carbon::parse($dateKey);
                    $dayPrefix = 'On ' . $dt->format('l');
                    $dateMain = strtoupper($dt->format('d F')) . '<br>' . $dt->format('Y');
                    $pillLabel = $dt->format('d M');
                } else {
                    $dayPrefix = 'Programme';
                    $dateMain = 'TO BE<br>ANNOUNCED';
                    $pillLabel = 'Day ' . $dayNum;
                }

                $navLinksHtml .= "\n    <a href=\"#{$secId}\" class=\"nav-pill\">" . e($pillLabel) . '</a>';

                $timelineItemsHtml = '';
                $venuesShown = [];

                foreach ($dayCeremonies as $c) {
                    $cTime = $c->ceramony_time ? self::formatTimeSafe($c->ceramony_time) : '';
                    $cVenue = self::resolveCeremonyVenue($c, $mainVenue);
                    $cImg = !empty($c->ceramony_image) ? asset('storage/' . $c->ceramony_image) : '';

                    $timelineItemsHtml .= '<div class="timeline-item">';
                    if ($cImg) {
                        $timelineItemsHtml .= '<div style="margin:0 auto 10px;width:100%;max-width:260px;height:135px;border-radius:10px;overflow:hidden;border:2px solid rgba(60,26,34,0.2);box-shadow:0 4px 12px rgba(60,26,34,0.12);"><img src="' . e($cImg) . '" alt="' . e($c->ceramony_name) . '" style="width:100%;height:100%;object-fit:cover;display:block;"></div>';
                    }
                    $timelineItemsHtml .= '<div class="timeline-title">' . e($c->ceramony_name) . '</div>';
                    if ($cTime) {
                        $timelineItemsHtml .= '<div class="timeline-time">' . e($cTime) . '</div>';
                    }
                    if (!empty($cVenue['name']) && $cVenue['name'] !== 'Venue to be announced') {
                        $timelineItemsHtml .= '<div style="font-size:11px;color:#552834;margin-top:4px;font-weight:500;">' . e($cVenue['name']) . '</div>';
                    }
                    $timelineItemsHtml .= '</div>';

                    $venueSig = mb_strtolower($cVenue['name'] . '|' . $cVenue['address']);
                    if (!isset($venuesShown[$venueSig])) {
                        $venuesShown[$venueSig] = $cVenue;
                    }
                }

                $venueCardsHtml = '';
                foreach ($venuesShown as $v) {
                    $mapHref = !empty($v['map'])
                        ? $v['map']
                        : 'https://maps.google.com/?q=' . urlencode(trim($v['name'] . ' ' . $v['address']));
                    $venueCardsHtml .= '
      <a href="' . e($mapHref) . '" target="_blank" rel="noopener noreferrer" class="venue-item" title="Click to view on Google Maps" style="margin-bottom:12px;">
        <div class="venue-icon-container">
          <svg viewBox="0 0 24 24">
            <path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5a2.5 2.5 0 1 1 0-5 2.5 2.5 0 0 1 0 5z"/>
          </svg>
        </div>
        <div class="venue-text-col">
          <span class="venue-heading">Venue</span>
          <span class="venue-place-name">' . e($v['name']) . '</span>'
                        . ($v['address'] ? '<span class="venue-address-line">' . e($v['address']) . '</span>' : '') . '
        </div>
      </a>';
                }

                $saveDateBanner = '';
                if ($dayNum === $grouped->count() && $grouped->count() >= 2) {
                    $saveDateBanner = '
      <img src="images/happywedsix/ੴ.png" alt="ੴ" class="save-the-date-ik" />
      <div class="save-the-date-title">Save The Date</div>
      <div class="save-the-date-wave-wrap">
        <svg viewBox="0 0 360 36" fill="none">
          <path d="M 10 28 C 90 28, 125 20, 155 10 C 170 4, 190 4, 205 10 C 235 20, 270 28, 350 28" stroke="#3c1a22" stroke-width="3" stroke-linecap="round"/>
          <path d="M 10 34 C 90 34, 125 26, 155 16 C 170 10, 190 10, 205 16 C 235 26, 270 34, 350 34" stroke="#3c1a22" stroke-width="1.4" stroke-linecap="round" opacity="0.6"/>
        </svg>
      </div>';
                }

                $dynamicSectionsHtml .= '
    <section class="invite-section section-day' . ($dayNum % 2 === 0 ? '2' : '1') . '" id="' . $secId . '">
      <img src="images/happywedsix/Group-2.png" alt="Floral Motif" class="side-flower-left" style="top: 180px;" />
      <img src="images/happywedsix/Group-3.png" alt="Floral Motif" class="side-flower-right" style="top: 280px;" />
      <div class="side-dotted-line side-dotted-left" style="top: 100px; height: 420px;"></div>
      <div class="side-dotted-line side-dotted-right" style="top: 100px; height: 420px;"></div>
      ' . $saveDateBanner . '
      <div class="date-header-group">
        <div class="date-prefix">' . e($dayPrefix) . '</div>
        <div class="date-primary">' . $dateMain . '</div>
      </div>
      <div class="timeline-container" style="position:relative;z-index:2;width:100%;">
        ' . $timelineItemsHtml . '
      </div>
      ' . $venueCardsHtml . '
    </section>' . "\n";

                $dayNum++;
            }
        }

        if ($familySectionHtml !== '') {
            $navLinksHtml .= "\n    <a href=\"#family-section\" class=\"nav-pill\">Family</a>";
        }
        if ($gallerySectionHtml !== '') {
            $navLinksHtml .= "\n    <a href=\"#gallery-section\" class=\"nav-pill\">Gallery</a>";
        }
        $navLinksHtml .= "\n    <a href=\"#section4\" class=\"nav-pill\">RSVP</a>";

        // Update nav pill bar
        $html = preg_replace(
            '/(<nav\s+class="nav-pill-bar"[^>]*>).*?(<\/nav>)/s',
            '$1' . "\n    " . $navLinksHtml . "\n  $2",
            $html,
            1
        );

        // Replace hardcoded section2 + section3 with dynamic ceremony sections + family + gallery
        $replacementBlock = $dynamicSectionsHtml . "\n" . $familySectionHtml . "\n" . $gallerySectionHtml . "\n";
        $replaced = false;
        if (preg_match('/<section[^>]*id="section2"[\s\S]*?<section[^>]*id="section3"[\s\S]*?<\/section>/s', $html)) {
            $html = preg_replace(
                '/<section[^>]*id="section2"[\s\S]*?<section[^>]*id="section3"[\s\S]*?<\/section>/s',
                $replacementBlock,
                $html,
                1
            );
            $replaced = true;
        }
        if (!$replaced && str_contains($html, 'id="section4"')) {
            $html = preg_replace('/(<section[^>]*id="section4")/s', $replacementBlock . '$1', $html, 1);
        }

        // In Guest Invitation view, hide happywedsix's built-in localStorage RSVP footer
        // so the real backend RSVP bar injected by GuestInvitationController is the single footer.
        if ($isGuestView) {
            $html = preg_replace('/<footer\s+class="rsvp-footer-fixed"[\s\S]*?<\/footer>/s', '', $html, 1);
        }

        return $html;
    }

    /**
     * Render happywedseven.html (Botanical Garden - Ivory & Gold).
     */
    protected static function renderHappyWedSeven(
        string $html,
        Collection $ceremonies,
        array $mainVenue,
        string $date,
        string $time,
        string $bride,
        string $groom,
        string $brideFather,
        string $brideMother,
        string $groomFather,
        string $groomMother,
        string $familySectionHtml,
        string $gallerySectionHtml
    ): string {
        $coupleAmp = e($bride) . ' &amp; ' . e($groom);

        if ($ceremonies->count() > 0) {
            $timelineHtml = "\n      <div class=\"relative max-w-4xl mx-auto\">\n";
            $timelineHtml .= "        <div aria-hidden=\"true\" class=\"absolute top-3 bottom-3 left-[19px] md:left-1/2 md:-translate-x-1/2 w-[1px] bg-goldLine\"></div>\n";

            $defaultImgs = [
                asset('images/happywed/Rectangle 3717.png'),
                asset('images/happywed/Rectangle 3721.png'),
                asset('images/happywed/Rectangle 3721 (3).png'),
                asset('images/happywedtwo/Rectangle 3721 (4).png'),
                asset('images/happywedtwo/Rectangle 3721 (5).png'),
            ];

            $calendarItemsHtml = '';

            foreach ($ceremonies as $idx => $c) {
                $cVenue = self::resolveCeremonyVenue($c, $mainVenue);
                $cDateRaw = $c->ceramony_date ? Carbon::parse($c->ceramony_date) : null;
                $cDateLabel = $cDateRaw ? strtoupper($cDateRaw->format('l, M d')) : strtoupper($date);
                $cDateCal = $cDateRaw ? $cDateRaw->format('D, M d') : $date;
                $cTimeFormatted = $c->ceramony_time ? self::formatTimeSafe($c->ceramony_time) : $time;
                $cName = $c->ceramony_name;
                $cNameLower = strtolower($cName);

                if (!empty($c->ceramony_image)) {
                    $cImg = asset('storage/' . $c->ceramony_image);
                } elseif (str_contains($cNameLower, 'mehendi') || str_contains($cNameLower, 'mehndi')) {
                    $cImg = asset('images/happywed/Rectangle 3721.png');
                } elseif (str_contains($cNameLower, 'haldi')) {
                    $cImg = asset('images/happywed/Rectangle 3718.png');
                } elseif (str_contains($cNameLower, 'sangeet') || str_contains($cNameLower, 'cocktail') || str_contains($cNameLower, 'dance') || str_contains($cNameLower, 'music')) {
                    $cImg = asset('images/happywed/Rectangle 3721 (3).png');
                } elseif (str_contains($cNameLower, 'wedding') || str_contains($cNameLower, 'phera') || str_contains($cNameLower, 'vivah') || str_contains($cNameLower, 'shaadi') || str_contains($cNameLower, 'marriage') || str_contains($cNameLower, 'mandap') || str_contains($cNameLower, 'baraat')) {
                    $cImg = asset('images/happywedtwo/Rectangle 3721 (4).png');
                } elseif (str_contains($cNameLower, 'engagement') || str_contains($cNameLower, 'ring') || str_contains($cNameLower, 'roka') || str_contains($cNameLower, 'shagun') || str_contains($cNameLower, 'save the date') || str_contains($cNameLower, 'reception')) {
                    $cImg = asset('images/happywed/Rectangle 3717.png');
                } elseif (str_contains($cNameLower, 'brunch') || str_contains($cNameLower, 'lunch') || str_contains($cNameLower, 'dinner') || str_contains($cNameLower, 'farewell') || str_contains($cNameLower, 'breakfast')) {
                    $cImg = asset('images/happywedtwo/Rectangle 3721 (5).png');
                } elseif (str_contains($cNameLower, 'pooja') || str_contains($cNameLower, 'puja') || str_contains($cNameLower, 'vidhi') || str_contains($cNameLower, 'hastamelap')) {
                    $cImg = asset('images/happywed/Rectangle 3719.png');
                } else {
                    $cImg = $defaultImgs[$idx % count($defaultImgs)];
                }

                if (str_contains($cNameLower, 'mehendi') || str_contains($cNameLower, 'mehndi')) {
                    $cIcon = 'spa';
                    $cCategory = 'WELCOME &amp; MEHENDI';
                } elseif (str_contains($cNameLower, 'haldi')) {
                    $cIcon = 'spa';
                    $cCategory = 'AUSPICIOUS HALDI';
                } elseif (str_contains($cNameLower, 'sangeet') || str_contains($cNameLower, 'cocktail') || str_contains($cNameLower, 'dance')) {
                    $cIcon = 'celebration';
                    $cCategory = 'SANGEET &amp; CELEBRATION';
                } elseif (str_contains($cNameLower, 'wedding') || str_contains($cNameLower, 'phera') || str_contains($cNameLower, 'vivah') || str_contains($cNameLower, 'mandap') || str_contains($cNameLower, 'baraat')) {
                    $cIcon = 'temple_hindu';
                    $cCategory = 'THE WEDDING CEREMONY';
                } elseif (str_contains($cNameLower, 'engagement') || str_contains($cNameLower, 'ring') || str_contains($cNameLower, 'save the date')) {
                    $cIcon = 'favorite';
                    $cCategory = 'THE ENGAGEMENT';
                } elseif (str_contains($cNameLower, 'reception')) {
                    $cIcon = 'celebration';
                    $cCategory = 'GRAND RECEPTION';
                } elseif (str_contains($cNameLower, 'brunch') || str_contains($cNameLower, 'lunch') || str_contains($cNameLower, 'dinner') || str_contains($cNameLower, 'farewell')) {
                    $cIcon = 'brunch_dining';
                    $cCategory = 'FEAST &amp; FAREWELL';
                } else {
                    $cIcon = 'celebration';
                    $cCategory = 'CEREMONY CELEBRATION';
                }

                $isEven = ($idx % 2 === 0);
                $mbClass = ($idx === $ceremonies->count() - 1) ? '' : 'mb-14 md:mb-20';

                $cardHtml = '
            <article class="bg-white/95 border border-goldBorder rounded-xl overflow-hidden shadow-card hover:shadow-cardHover transition-all duration-300 max-w-md group">
              <div class="relative w-full h-44 sm:h-48 overflow-hidden bg-amber-50">
                <img
                  src="' . e($cImg) . '"
                  alt="' . e($cName) . '"
                  class="w-full h-full object-cover object-center group-hover:scale-105 transition-transform duration-500"
                  onerror="this.style.display=\'none\'"
                />
                <div class="absolute inset-0 bg-gradient-to-t from-black/55 via-black/10 to-transparent pointer-events-none"></div>
                <span class="absolute bottom-3 left-3 text-[10px] font-bold uppercase tracking-[0.15em] text-white bg-forestDark/85 backdrop-blur-sm px-2.5 py-1 rounded shadow-sm">
                  ' . $cCategory . '
                </span>
                ' . ($cTimeFormatted ? '<span class="absolute bottom-3 right-3 text-[11px] font-semibold text-white bg-black/60 backdrop-blur-sm px-2.5 py-0.5 rounded">' . e($cTimeFormatted) . '</span>' : '') . '
              </div>
              <div class="p-5 sm:p-6">
                <h2 class="font-serif font-bold text-xl sm:text-[22px] text-charcoal mb-2 leading-snug">
                  ' . e($cName) . '
                </h2>
                <p class="text-xs sm:text-[13px] leading-relaxed text-bodyMuted mb-4">
                  Join us to celebrate the auspicious ' . e($cName) . ' of ' . $coupleAmp . ' and bless the couple with your gracious presence.
                </p>
                <div class="flex items-center gap-1.5 text-[11px] sm:text-xs font-medium text-forestText">
                  <span class="material-symbols-outlined text-[16px] text-forestText">location_on</span>
                  <span>' . e($cVenue['name']) . '</span>
                </div>
              </div>
            </article>';

                if ($isEven) {
                    $timelineHtml .= '
        <div class="timeline-reveal is-visible relative grid grid-cols-[40px_1fr] md:grid-cols-[1fr_56px_1fr] items-center gap-x-4 md:gap-x-6 ' . $mbClass . '">
          <div class="hidden md:flex justify-end pr-4">
            <span class="text-[11px] font-semibold uppercase tracking-[0.16em] text-forestText">' . e($cDateLabel) . '</span>
          </div>
          <div class="relative z-10 flex justify-center">
            <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-lg bg-forestDark text-ivory flex items-center justify-center shadow-sm ring-4 ring-ivory">
              <span class="material-symbols-outlined text-[18px] sm:text-[20px]">' . $cIcon . '</span>
            </div>
          </div>
          <div class="md:pl-4">
            <span class="block md:hidden text-[10px] font-semibold uppercase tracking-[0.16em] text-forestText mb-2">' . e($cDateLabel) . '</span>
            ' . $cardHtml . '
          </div>
        </div>' . "\n";
                } else {
                    $timelineHtml .= '
        <div class="timeline-reveal is-visible relative grid grid-cols-[40px_1fr] md:grid-cols-[1fr_56px_1fr] items-center gap-x-4 md:gap-x-6 ' . $mbClass . '">
          <div class="order-2 md:order-1 md:pr-4 flex md:justify-end">
            <div class="w-full max-w-md">
              <span class="block md:hidden text-[10px] font-semibold uppercase tracking-[0.16em] text-forestText mb-2">' . e($cDateLabel) . '</span>
              ' . $cardHtml . '
            </div>
          </div>
          <div class="order-1 md:order-2 relative z-10 flex justify-center">
            <div class="w-9 h-9 sm:w-10 sm:h-10 rounded-lg bg-forestDark text-ivory flex items-center justify-center shadow-sm ring-4 ring-ivory">
              <span class="material-symbols-outlined text-[18px] sm:text-[20px]">' . $cIcon . '</span>
            </div>
          </div>
          <div class="hidden md:flex md:order-3 justify-start pl-4">
            <span class="text-[11px] font-semibold uppercase tracking-[0.16em] text-forestText">' . e($cDateLabel) . '</span>
          </div>
        </div>' . "\n";
                }

                $calendarItemsHtml .= '
          <div class="p-3.5 rounded-lg bg-ivory border border-goldLine flex justify-between items-center">
            <div>
              <p class="font-semibold text-charcoal">' . e($cDateCal) . ' • ' . e($cName) . '</p>
              <p class="text-xs text-bodyMuted">' . e($cTimeFormatted) . ' • ' . e($cVenue['name']) . '</p>
            </div>
            <span class="text-xs font-semibold text-forestText">Event ' . ($idx + 1) . '</span>
          </div>';
            }

            $timelineHtml .= "      </div>\n    ";

            $html = preg_replace('/(<div\s+id="view-events"[^>]*>).*?(<\/div>\s*<!--\s*VIEW B:)/s', '$1' . $timelineHtml . '$2', $html, 1);

            if (!empty($calendarItemsHtml)) {
                $html = preg_replace(
                    '/(<div\s+id="view-calendar"[^>]*>.*?<div\s+class="space-y-3\s+text-sm">).*?(<\/div>\s*<\/div>\s*<\/div>\s*<!--\s*VIEW D:)/s',
                    '$1' . $calendarItemsHtml . "\n        $2",
                    $html,
                    1
                );
            }
        } else {
            $emptyTimeline = '<div class="max-w-lg mx-auto bg-white border border-goldBorder rounded-xl p-8 text-center shadow-card text-sm text-bodyMuted">Wedding ceremonies schedule will be updated shortly.</div>';
            $html = preg_replace('/(<div\s+id="view-events"[^>]*>).*?(<\/div>\s*<!--\s*VIEW B:)/s', '$1' . $emptyTimeline . '$2', $html, 1);
        }

        // Update #view-invitation parent lines cleanly if configured
        $parentsLine = '';
        if ($brideFather || $brideMother || $groomFather || $groomMother) {
            $bP = trim(($brideMother ? 'Smt. ' . $brideMother : '') . ($brideMother && $brideFather ? ' & ' : '') . ($brideFather ? 'Shri ' . $brideFather : ''));
            $gP = trim(($groomMother ? 'Smt. ' . $groomMother : '') . ($groomMother && $groomFather ? ' & ' : '') . ($groomFather ? 'Shri ' . $groomFather : ''));
            $parentsLine = '<div class="text-xs text-bodyMuted mb-4 space-y-1">';
            if ($bP) {
                $parentsLine .= '<p><strong class="text-forestDark">' . e($bride) . '</strong> (D/o ' . e($bP) . ')</p>';
            }
            if ($gP) {
                $parentsLine .= '<p><strong class="text-forestDark">' . e($groom) . '</strong> (S/o ' . e($gP) . ')</p>';
            }
            $parentsLine .= '</div>';
            $html = preg_replace(
                '/(<div\s+id="view-invitation"[\s\S]*?<h2[^>]*>[\s\S]*?<\/h2>)/s',
                '$1' . $parentsLine,
                $html,
                1
            );
        }

        // Update .ics download event details
        $html = str_replace(
            "SUMMARY:Arjun & Diya Wedding Weekend",
            'SUMMARY:' . addslashes($bride . ' & ' . $groom . ' Wedding'),
            $html
        );
        $html = str_replace(
            "LOCATION:The Royal Palace & Orchards, Jaipur",
            'LOCATION:' . addslashes($mainVenue['name'] . ($mainVenue['address'] ? ', ' . $mainVenue['address'] : '')),
            $html
        );

        // Inject Family Details & Gallery right before bottom CTA card ('Celebrating our Story')
        $extras = $familySectionHtml . $gallerySectionHtml;
        if ($extras !== '') {
            if (str_contains($html, '<!-- DYNAMIC_FAMILY_SLOT -->') || str_contains($html, '<!-- DYNAMIC_GALLERY_SLOT -->')) {
                $html = str_replace('<!-- DYNAMIC_FAMILY_SLOT -->', $familySectionHtml, $html);
                $html = str_replace('<!-- DYNAMIC_GALLERY_SLOT -->', $gallerySectionHtml, $html);
            } elseif (preg_match('/<section[^>]*aria-labelledby="cta-heading"/i', $html)) {
                $html = preg_replace('/(<section[^>]*aria-labelledby="cta-heading")/i', $extras . "\n    $1", $html, 1);
            } elseif (stripos($html, '</main>') !== false) {
                $html = preg_replace('/<\/main>/i', $extras . "\n  </main>", $html, 1);
            }
        }

        return $html;
    }

    /**
     * Support custom/uploaded HTML templates with explicit placeholders.
     */
    protected static function renderCustomTemplatePlaceholders(
        string $html,
        Collection $ceremonies,
        array $mainVenue,
        Collection $pictures,
        Collection $albums,
        Collection $videos,
        ?SaveDate $saveDate,
        string $familySectionHtml,
        string $gallerySectionHtml
    ): string {
        // CEREMONY_ITEM loop
        if (preg_match('/<!--\s*CEREMONY_ITEM\s*-->(.*?)<!--\s*\/CEREMONY_ITEM\s*-->/s', $html, $matches)) {
            $rendered = '';
            foreach ($ceremonies as $c) {
                $cVenue = self::resolveCeremonyVenue($c, $mainVenue);
                $cDate = $c->ceramony_date ? Carbon::parse($c->ceramony_date)->format('d M Y') : '';
                $cTime = $c->ceramony_time ? self::formatTimeSafe($c->ceramony_time) : '';
                $cImage = !empty($c->ceramony_image) ? asset('storage/' . $c->ceramony_image) : '';
                $rendered .= str_replace(
                    ['[CERAMONY_NAME]', '[CERAMONY_DATE]', '[CERAMONY_TIME]', '[CERAMONY_IMAGE]', '[VENUE_NAME]'],
                    [e($c->ceramony_name), e($cDate), e($cTime), e($cImage), e($cVenue['name'])],
                    $matches[1]
                );
            }
            $html = preg_replace('/<!--\s*CEREMONY_ITEM\s*-->.*?<!--\s*\/CEREMONY_ITEM\s*-->/s', $rendered, $html, 1);
        } elseif (str_contains($html, '[CEREMONIES]')) {
            $cHtml = '<div class="ceremonies-container">';
            foreach ($ceremonies as $c) {
                $cDate = $c->ceramony_date ? Carbon::parse($c->ceramony_date)->format('d M Y') : '';
                $cTime = $c->ceramony_time ? self::formatTimeSafe($c->ceramony_time) : '';
                $cImage = !empty($c->ceramony_image) ? asset('storage/' . $c->ceramony_image) : '';
                $cHtml .= '<div class="ceremony-item">';
                if ($cImage) {
                    $cHtml .= '<img src="' . e($cImage) . '" alt="' . e($c->ceramony_name) . '" class="ceremony-image">';
                }
                $cHtml .= '<h4 class="ceremony-title">' . e($c->ceramony_name) . '</h4>';
                $cHtml .= '<p class="ceremony-datetime">' . e(trim($cDate . ($cTime ? ' at ' . $cTime : ''))) . '</p>';
                $cHtml .= '</div>';
            }
            $cHtml .= '</div>';
            $html = str_replace('[CEREMONIES]', $cHtml, $html);
        }

        // GALLERY_ITEM loop
        if (preg_match('/<!--\s*GALLERY_ITEM\s*-->(.*?)<!--\s*\/GALLERY_ITEM\s*-->/s', $html, $matches)) {
            $rendered = '';
            foreach ($pictures as $pic) {
                $rendered .= str_replace('[GALLERY_IMAGE]', asset('storage/' . $pic->picture), $matches[1]);
            }
            $html = preg_replace('/<!--\s*GALLERY_ITEM\s*-->.*?<!--\s*\/GALLERY_ITEM\s*-->/s', $rendered, $html, 1);
        } elseif (str_contains($html, '[GALLERY]')) {
            $html = str_replace('[GALLERY]', self::buildPhotosOnlyHtml($pictures, 'lavender'), $html);
        }

        // ALBUM_ITEM loop
        if (preg_match('/<!--\s*ALBUM_ITEM\s*-->(.*?)<!--\s*\/ALBUM_ITEM\s*-->/s', $html, $matches)) {
            $rendered = '';
            foreach ($albums as $album) {
                $cover = !empty($album->album_images) && is_array($album->album_images) ? asset('storage/' . $album->album_images[0]) : '';
                $rendered .= str_replace(['[ALBUM_IMAGE]', '[ALBUM_NAME]'], [$cover, e($album->album_name)], $matches[1]);
            }
            $html = preg_replace('/<!--\s*ALBUM_ITEM\s*-->.*?<!--\s*\/ALBUM_ITEM\s*-->/s', $rendered, $html, 1);
        } elseif (str_contains($html, '[ALBUMS]')) {
            $html = str_replace('[ALBUMS]', self::buildAlbumsOnlyHtml($albums, 'lavender'), $html);
        }

        // VIDEO_ITEM loop
        if (preg_match('/<!--\s*VIDEO_ITEM\s*-->(.*?)<!--\s*\/VIDEO_ITEM\s*-->/s', $html, $matches)) {
            $rendered = '';
            foreach ($videos as $vid) {
                $rendered .= str_replace('[VIDEO_URL]', asset('storage/' . $vid->videos), $matches[1]);
            }
            $html = preg_replace('/<!--\s*VIDEO_ITEM\s*-->.*?<!--\s*\/VIDEO_ITEM\s*-->/s', $rendered, $html, 1);
        } elseif (str_contains($html, '[VIDEOS]')) {
            $html = str_replace('[VIDEOS]', self::buildVideosOnlyHtml($videos, 'lavender'), $html);
        }

        // If custom template has no gallery/family placeholders, append cleanly before </body>
        $hasGalleryToken = str_contains($html, '[GALLERY]') || str_contains($html, '[GALLERY_SECTION]');
        $hasFamilyToken = str_contains($html, '[FAMILY_DETAILS]');
        $append = '';
        if (!$hasFamilyToken && $familySectionHtml !== '') {
            $append .= $familySectionHtml;
        }
        if (!$hasGalleryToken && $gallerySectionHtml !== '') {
            $append .= $gallerySectionHtml;
        }
        if ($append !== '') {
            if (stripos($html, '</body>') !== false) {
                $html = preg_replace('/<\/body>/i', $append . "\n</body>", $html, 1);
            } else {
                $html .= $append;
            }
        }

        return $html;
    }

    /**
     * Build themed Host Family Details HTML section (only when is_active = 1 and has content).
     */
    protected static function buildFamilySectionHtml(?HostFamilyDetails $hfamily, string $themeKey): string
    {
        if (!$hfamily || !$hfamily->is_active) {
            return '';
        }

        $topics = [];
        $keys = ['one', 'two', 'three', 'four', 'five', 'six'];
        foreach ($keys as $key) {
            $title = trim((string) ($hfamily->{'topic_title_' . $key} ?? ''));
            $body = trim((string) ($hfamily->{'text' . $key} ?? ''));
            if ($title !== '' || $body !== '') {
                $topics[] = ['title' => $title, 'body' => $body];
            }
        }
        $footerNote = trim((string) ($hfamily->textseven ?? ''));

        if (empty($topics) && $footerNote === '') {
            return '';
        }

        $t = self::getThemePalette($themeKey);

        // Allow host-selected colors if valid hex, while preserving harmony
        $headingColor = $t['heading'];
        $bodyColor = $t['body'];

        $bgStyle = '';
        if ($hfamily->selected_background_id && $hfamily->background && !empty($hfamily->background->image_path)) {
            $bgUrl = asset('storage/' . $hfamily->background->image_path);
            $bgStyle = "background-image:linear-gradient(rgba(255,255,255,0.82),rgba(255,255,255,0.88)),url('" . e($bgUrl) . "');background-size:cover;background-position:center;";
        }

        $html = '<section id="family-section" style="position:relative;z-index:15;margin:32px auto;padding:0 16px;max-width:' . $t['maxWidth'] . ';box-sizing:border-box;">';
        $html .= '<div style="' . $bgStyle . 'background-color:' . $t['cardBg'] . ';border:1px solid ' . $t['border'] . ';border-radius:' . $t['radius'] . ';padding:26px 20px;box-shadow:' . $t['shadow'] . ';text-align:center;">';

        // Section Heading
        $html .= '<div style="margin-bottom:18px;">';
        $html .= '<p style="font-size:10px;font-weight:700;letter-spacing:0.18em;text-transform:uppercase;color:' . $t['accent'] . ';margin:0 0 4px;">WITH LOVE &amp; BLESSINGS</p>';
        $html .= '<h3 style="font-family:' . $t['scriptFont'] . ';font-size:' . $t['titleSize'] . ';color:' . $headingColor . ';margin:0;line-height:1.2;">Our Family</h3>';
        $html .= '<div style="width:64px;height:2px;background:' . $t['divider'] . ';margin:10px auto 0;border-radius:99px;"></div>';
        $html .= '</div>';

        // Topics grid
        if (!empty($topics)) {
            $html .= '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px;text-align:center;">';
            foreach ($topics as $topic) {
                $html .= '<div style="background:' . $t['itemBg'] . ';border:1px solid ' . $t['itemBorder'] . ';border-radius:12px;padding:14px 12px;">';
                if ($topic['title'] !== '') {
                    $html .= '<h4 style="font-family:' . $t['serifFont'] . ';font-size:14px;font-weight:700;color:' . $headingColor . ';margin:0 0 6px;">' . e($topic['title']) . '</h4>';
                }
                if ($topic['body'] !== '') {
                    $html .= '<p style="font-size:12px;line-height:1.6;color:' . $bodyColor . ';margin:0;white-space:pre-line;">' . e($topic['body']) . '</p>';
                }
                $html .= '</div>';
            }
            $html .= '</div>';
        }

        if ($footerNote !== '') {
            $html .= '<div style="margin-top:16px;padding-top:14px;border-top:1px dashed ' . $t['border'] . ';">';
            $html .= '<p style="font-size:12px;font-style:italic;line-height:1.6;color:' . $bodyColor . ';margin:0;white-space:pre-line;">' . e($footerNote) . '</p>';
            $html .= '</div>';
        }

        $html .= '</div></section>';

        return $html;
    }

    /**
     * Build themed Gallery HTML section with SEPARATE Photos, Albums, and Videos blocks.
     */
    protected static function buildGallerySectionHtml(
        Collection $pictures,
        Collection $albums,
        Collection $videos,
        string $themeKey
    ): string {
        if ($pictures->isEmpty() && $albums->isEmpty() && $videos->isEmpty()) {
            return '';
        }

        $t = self::getThemePalette($themeKey);

        $html = '<section id="gallery-section" style="position:relative;z-index:15;margin:32px auto;padding:0 16px;max-width:' . $t['maxWidth'] . ';box-sizing:border-box;">';
        $html .= '<div style="background:' . $t['cardBg'] . ';border:1px solid ' . $t['border'] . ';border-radius:' . $t['radius'] . ';padding:26px 18px;box-shadow:' . $t['shadow'] . ';text-align:center;">';

        // Main Gallery Header
        $html .= '<div style="margin-bottom:20px;">';
        $html .= '<p style="font-size:10px;font-weight:700;letter-spacing:0.18em;text-transform:uppercase;color:' . $t['accent'] . ';margin:0 0 4px;">CHERISHED MEMORIES</p>';
        $html .= '<h3 style="font-family:' . $t['scriptFont'] . ';font-size:' . $t['titleSize'] . ';color:' . $t['heading'] . ';margin:0;line-height:1.2;">Wedding Gallery</h3>';
        $html .= '<div style="width:64px;height:2px;background:' . $t['divider'] . ';margin:10px auto 0;border-radius:99px;"></div>';
        $html .= '</div>';

        // 1. PHOTOS (Separate section)
        if ($pictures->count() > 0) {
            $html .= self::buildSubHeader('Photos', $pictures->count(), $t);
            $html .= self::buildPhotosOnlyHtml($pictures, $themeKey);
        }

        // 2. ALBUMS (Separate section)
        if ($albums->count() > 0) {
            $html .= self::buildSubHeader('Albums', $albums->count(), $t, $pictures->count() > 0);
            $html .= self::buildAlbumsOnlyHtml($albums, $themeKey);
        }

        // 3. VIDEOS (Separate section)
        if ($videos->count() > 0) {
            $html .= self::buildSubHeader('Videos', $videos->count(), $t, ($pictures->count() > 0 || $albums->count() > 0));
            $html .= self::buildVideosOnlyHtml($videos, $themeKey);
        }

        $html .= '</div></section>';

        return $html;
    }

    protected static function buildSubHeader(string $label, int $count, array $t, bool $addTopSpacing = false): string
    {
        $mt = $addTopSpacing ? 'margin-top:26px;padding-top:20px;border-top:1px dashed ' . $t['border'] . ';' : '';
        return '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;' . $mt . '">'
            . '<h4 style="font-family:' . $t['serifFont'] . ';font-size:15px;font-weight:700;color:' . $t['heading'] . ';margin:0;letter-spacing:0.03em;">' . e($label) . '</h4>'
            . '<span style="font-size:10px;font-weight:700;color:' . $t['accent'] . ';background:' . $t['badgeBg'] . ';border:1px solid ' . $t['itemBorder'] . ';padding:2px 9px;border-radius:999px;">' . $count . '</span>'
            . '</div>';
    }

    protected static function buildPhotosOnlyHtml(Collection $pictures, string $themeKey): string
    {
        $t = self::getThemePalette($themeKey);
        $urls = [];
        foreach ($pictures as $pic) {
            $urls[] = asset('storage/' . $pic->picture);
        }
        $urlsAttr = e(json_encode($urls));

        $html = '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(125px,1fr));gap:10px;" data-hw-photo-group="' . $urlsAttr . '">';
        foreach ($pictures as $idx => $pic) {
            $src = asset('storage/' . $pic->picture);
            $html .= '<button type="button" onclick="hwOpenLightboxFromEl(this,' . $idx . ')" style="padding:0;border:1.5px solid ' . $t['itemBorder'] . ';border-radius:12px;overflow:hidden;cursor:pointer;background:' . $t['itemBg'] . ';aspect-ratio:1/1;display:block;transition:transform 0.25s,box-shadow 0.25s;" onmouseover="this.style.transform=\'scale(1.03)\'" onmouseout="this.style.transform=\'scale(1)\'">';
            $html .= '<img src="' . e($src) . '" alt="Wedding Photo ' . ($idx + 1) . '" loading="lazy" style="width:100%;height:100%;object-fit:cover;display:block;">';
            $html .= '</button>';
        }
        $html .= '</div>';

        return $html;
    }

    protected static function buildAlbumsOnlyHtml(Collection $albums, string $themeKey): string
    {
        $t = self::getThemePalette($themeKey);
        $html = '<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px;">';
        foreach ($albums as $album) {
            $imgs = is_array($album->album_images) ? array_values(array_filter($album->album_images)) : [];
            $fullUrls = array_map(fn ($p) => asset('storage/' . $p), $imgs);
            $cover = $fullUrls[0] ?? '';
            $count = count($fullUrls);
            $payload = e(json_encode([
                'name' => $album->album_name,
                'images' => $fullUrls,
            ]));

            $html .= '<button type="button" onclick="hwOpenAlbum(this)" data-album="' . $payload . '" style="padding:0;border:1.5px solid ' . $t['itemBorder'] . ';border-radius:14px;overflow:hidden;cursor:pointer;background:' . $t['itemBg'] . ';text-align:left;box-shadow:0 3px 10px rgba(0,0,0,0.06);transition:transform 0.25s;" onmouseover="this.style.transform=\'translateY(-3px)\'" onmouseout="this.style.transform=\'translateY(0)\'">';
            $html .= '<div style="position:relative;width:100%;aspect-ratio:4/3;background:' . $t['badgeBg'] . ';overflow:hidden;">';
            if ($cover) {
                $html .= '<img src="' . e($cover) . '" alt="' . e($album->album_name) . '" loading="lazy" style="width:100%;height:100%;object-fit:cover;display:block;">';
            }
            $html .= '<span style="position:absolute;top:8px;right:8px;background:rgba(0,0,0,0.65);color:#fff;font-size:10px;font-weight:700;padding:2px 8px;border-radius:999px;backdrop-filter:blur(4px);">' . $count . ' Photos</span>';
            $html .= '</div>';
            $html .= '<div style="padding:10px 10px 11px;">';
            $html .= '<div style="font-family:' . $t['serifFont'] . ';font-size:13px;font-weight:700;color:' . $t['heading'] . ';white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' . e($album->album_name) . '</div>';
            $html .= '<div style="font-size:10px;color:' . $t['accent'] . ';margin-top:2px;font-weight:600;">Tap to view album &rarr;</div>';
            $html .= '</div>';
            $html .= '</button>';
        }
        $html .= '</div>';

        return $html;
    }

    protected static function buildVideosOnlyHtml(Collection $videos, string $themeKey): string
    {
        $t = self::getThemePalette($themeKey);
        $html = '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;">';
        foreach ($videos as $vid) {
            $src = asset('storage/' . $vid->videos);
            $html .= '<div style="border:1.5px solid ' . $t['itemBorder'] . ';border-radius:14px;overflow:hidden;background:#000;box-shadow:0 3px 10px rgba(0,0,0,0.12);">';
            $html .= '<video controls preload="metadata" playsinline style="width:100%;max-height:240px;display:block;background:#000;">';
            $html .= '<source src="' . e($src) . '">';
            $html .= 'Your browser does not support video playback.';
            $html .= '</video>';
            $html .= '</div>';
        }
        $html .= '</div>';

        return $html;
    }

    protected static function buildSaveDateHtml(?SaveDate $saveDate): string
    {
        if (!$saveDate) {
            return '';
        }
        $html = '<div class="save-the-date-container" style="text-align:center;margin:20px 0;">';
        if (!empty($saveDate->image)) {
            $html .= '<img class="save-the-date-image" src="' . e(asset('storage/' . $saveDate->image)) . '" style="max-width:220px;border-radius:8px;margin-bottom:10px;box-shadow:0 2px 6px rgba(0,0,0,0.15);"><br>';
        }
        $html .= '<p class="save-the-date-text">' . e($saveDate->message) . '</p>';
        $html .= '</div>';
        return $html;
    }

    /**
     * Design tokens matching each of the 4 invitation HTML templates.
     */
    protected static function getThemePalette(string $themeKey): array
    {
        return match ($themeKey) {
            'golden' => [
                'maxWidth' => '480px',
                'cardBg' => 'rgba(255, 252, 238, 0.92)',
                'itemBg' => 'rgba(255, 255, 255, 0.85)',
                'badgeBg' => 'rgba(194, 166, 97, 0.16)',
                'border' => '#d6c184',
                'itemBorder' => '#e2d2a0',
                'heading' => '#5f460e',
                'body' => '#654922',
                'accent' => '#9f7d24',
                'divider' => 'linear-gradient(90deg, transparent, #b59029, transparent)',
                'scriptFont' => "'Great Vibes', 'Cormorant Garamond', cursive",
                'serifFont' => "'Cormorant Garamond', Georgia, serif",
                'titleSize' => '32px',
                'radius' => '18px',
                'shadow' => '0 8px 26px rgba(95, 70, 14, 0.10)',
                'modalBg' => '#fbf3be',
                'btnBg' => '#846b38',
            ],
            'saffron' => [
                'maxWidth' => '430px',
                'cardBg' => 'rgba(255, 244, 214, 0.86)',
                'itemBg' => 'rgba(255, 252, 242, 0.78)',
                'badgeBg' => 'rgba(60, 26, 34, 0.08)',
                'border' => 'rgba(60, 26, 34, 0.25)',
                'itemBorder' => 'rgba(60, 26, 34, 0.22)',
                'heading' => '#3c1a22',
                'body' => '#552834',
                'accent' => '#8a4a0a',
                'divider' => 'linear-gradient(90deg, transparent, #3c1a22, transparent)',
                'scriptFont' => "'Great Vibes', 'Cinzel', cursive",
                'serifFont' => "'Cinzel', Georgia, serif",
                'titleSize' => '34px',
                'radius' => '16px',
                'shadow' => '0 8px 24px rgba(60, 26, 34, 0.12)',
                'modalBg' => '#fff4d6',
                'btnBg' => '#3c1a22',
            ],
            'botanical' => [
                'maxWidth' => '780px',
                'cardBg' => 'rgba(255, 255, 255, 0.96)',
                'itemBg' => '#FCFBF7',
                'badgeBg' => '#E5F4EB',
                'border' => '#DFC882',
                'itemBorder' => '#E8DCC0',
                'heading' => '#183a28',
                'body' => '#5a625e',
                'accent' => '#b08b36',
                'divider' => 'linear-gradient(90deg, transparent, #DFC882, transparent)',
                'scriptFont' => "'Playfair Display', Georgia, serif",
                'serifFont' => "'Playfair Display', Georgia, serif",
                'titleSize' => '28px',
                'radius' => '14px',
                'shadow' => '0 8px 28px rgba(24, 58, 40, 0.07)',
                'modalBg' => '#FCFBF7',
                'btnBg' => '#183a28',
            ],
            default => [ // lavender (happywed.html)
                'maxWidth' => '410px',
                'cardBg' => 'rgba(255, 255, 255, 0.90)',
                'itemBg' => 'rgba(248, 244, 255, 0.95)',
                'badgeBg' => 'rgba(142, 55, 184, 0.10)',
                'border' => '#e2d4f4',
                'itemBorder' => '#d8c2f0',
                'heading' => '#8e37b8',
                'body' => '#4b4453',
                'accent' => '#7c3aed',
                'divider' => 'linear-gradient(90deg, transparent, #8e37b8, transparent)',
                'scriptFont' => "'Lobster Two', 'Courgette', cursive",
                'serifFont' => "'Playfair Display', Georgia, serif",
                'titleSize' => '28px',
                'radius' => '22px',
                'shadow' => '0 10px 28px rgba(142, 55, 184, 0.12)',
                'modalBg' => '#ffffff',
                'btnBg' => '#8e37b8',
            ],
        };
    }

    /**
     * Pure vanilla JS Lightbox & Album viewer modal matching the active theme.
     */
    protected static function buildLightboxAssets(string $themeKey): string
    {
        $t = self::getThemePalette($themeKey);
        return '
<div id="hwLightbox" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.92);align-items:center;justify-content:center;padding:16px;" onclick="if(event.target===this)hwCloseLightbox()">
  <button type="button" onclick="hwCloseLightbox()" aria-label="Close" style="position:absolute;top:16px;right:18px;width:40px;height:40px;border-radius:50%;border:none;background:rgba(255,255,255,0.18);color:#fff;font-size:24px;line-height:1;cursor:pointer;">&times;</button>
  <button type="button" id="hwLbPrev" onclick="hwStepLightbox(-1)" aria-label="Previous" style="position:absolute;left:14px;top:50%;transform:translateY(-50%);width:42px;height:42px;border-radius:50%;border:none;background:rgba(255,255,255,0.18);color:#fff;font-size:24px;cursor:pointer;">&#8249;</button>
  <img id="hwLbImg" src="" alt="Preview" style="max-width:92vw;max-height:84vh;border-radius:10px;box-shadow:0 10px 35px rgba(0,0,0,0.5);object-fit:contain;">
  <button type="button" id="hwLbNext" onclick="hwStepLightbox(1)" aria-label="Next" style="position:absolute;right:14px;top:50%;transform:translateY(-50%);width:42px;height:42px;border-radius:50%;border:none;background:rgba(255,255,255,0.18);color:#fff;font-size:24px;cursor:pointer;">&#8250;</button>
  <div id="hwLbCounter" style="position:absolute;bottom:16px;left:50%;transform:translateX(-50%);color:#fff;font-size:12px;font-weight:600;background:rgba(0,0,0,0.5);padding:4px 12px;border-radius:999px;"></div>
</div>
<div id="hwAlbumModal" style="display:none;position:fixed;inset:0;z-index:9998;background:rgba(0,0,0,0.75);align-items:center;justify-content:center;padding:16px;" onclick="if(event.target===this)hwCloseAlbum()">
  <div style="background:' . $t['modalBg'] . ';border:1.5px solid ' . $t['border'] . ';border-radius:18px;max-width:760px;width:100%;max-height:86vh;display:flex;flex-direction:column;overflow:hidden;box-shadow:0 20px 50px rgba(0,0,0,0.35);">
    <div style="display:flex;align-items:center;justify-content:space-between;padding:14px 18px;border-bottom:1px solid ' . $t['border'] . ';">
      <h4 id="hwAlbumTitle" style="margin:0;font-family:' . $t['serifFont'] . ';font-size:18px;font-weight:700;color:' . $t['heading'] . ';">Album</h4>
      <button type="button" onclick="hwCloseAlbum()" style="border:none;background:' . $t['btnBg'] . ';color:#fff;width:30px;height:30px;border-radius:50%;font-size:18px;line-height:1;cursor:pointer;">&times;</button>
    </div>
    <div id="hwAlbumGrid" style="padding:16px;overflow-y:auto;display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:10px;"></div>
  </div>
</div>
<script>
(function(){
  let hwImages = [];
  let hwIndex = 0;

  function hwShowLb() {
    const lb = document.getElementById("hwLightbox");
    const img = document.getElementById("hwLbImg");
    const cnt = document.getElementById("hwLbCounter");
    const prev = document.getElementById("hwLbPrev");
    const next = document.getElementById("hwLbNext");
    if (!lb || !img || !hwImages.length) return;
    img.src = hwImages[hwIndex];
    cnt.textContent = (hwIndex + 1) + " / " + hwImages.length;
    prev.style.display = hwImages.length > 1 ? "block" : "none";
    next.style.display = hwImages.length > 1 ? "block" : "none";
    lb.style.display = "flex";
    document.body.style.overflow = "hidden";
  }

  window.hwOpenLightboxFromEl = function(btn, idx) {
    const wrap = btn.closest("[data-hw-photo-group]");
    if (!wrap) return;
    try { hwImages = JSON.parse(wrap.getAttribute("data-hw-photo-group") || "[]"); } catch(e) { hwImages = []; }
    hwIndex = idx || 0;
    hwShowLb();
  };

  window.hwOpenLightboxList = function(list, idx) {
    hwImages = list || [];
    hwIndex = idx || 0;
    hwShowLb();
  };

  window.hwStepLightbox = function(dir) {
    if (!hwImages.length) return;
    hwIndex = (hwIndex + dir + hwImages.length) % hwImages.length;
    hwShowLb();
  };

  window.hwCloseLightbox = function() {
    const lb = document.getElementById("hwLightbox");
    if (lb) lb.style.display = "none";
    const am = document.getElementById("hwAlbumModal");
    if (!am || am.style.display !== "flex") {
      document.body.style.overflow = "";
    }
  };

  window.hwOpenAlbum = function(btn) {
    const modal = document.getElementById("hwAlbumModal");
    const title = document.getElementById("hwAlbumTitle");
    const grid = document.getElementById("hwAlbumGrid");
    if (!modal || !title || !grid) return;
    let data = { name: "Album", images: [] };
    try { data = JSON.parse(btn.getAttribute("data-album") || "{}"); } catch(e) {}
    title.textContent = data.name || "Album";
    grid.innerHTML = "";
    const imgs = data.images || [];
    if (!imgs.length) {
      grid.innerHTML = "<p style=\"grid-column:1/-1;text-align:center;color:#666;font-size:13px;\">No photos in this album yet.</p>";
    } else {
      imgs.forEach(function(url, i) {
        const b = document.createElement("button");
        b.type = "button";
        b.style.cssText = "padding:0;border:1px solid rgba(0,0,0,0.12);border-radius:10px;overflow:hidden;cursor:pointer;aspect-ratio:1/1;background:#fff;";
        b.onclick = function(){ window.hwOpenLightboxList(imgs, i); };
        const im = document.createElement("img");
        im.src = url;
        im.loading = "lazy";
        im.style.cssText = "width:100%;height:100%;object-fit:cover;display:block;";
        b.appendChild(im);
        grid.appendChild(b);
      });
    }
    modal.style.display = "flex";
    document.body.style.overflow = "hidden";
  };

  window.hwCloseAlbum = function() {
    const modal = document.getElementById("hwAlbumModal");
    if (modal) modal.style.display = "none";
    document.body.style.overflow = "";
  };

  document.addEventListener("keydown", function(e) {
    const lb = document.getElementById("hwLightbox");
    if (lb && lb.style.display === "flex") {
      if (e.key === "Escape") window.hwCloseLightbox();
      if (e.key === "ArrowLeft") window.hwStepLightbox(-1);
      if (e.key === "ArrowRight") window.hwStepLightbox(1);
      return;
    }
    const am = document.getElementById("hwAlbumModal");
    if (am && am.style.display === "flex" && e.key === "Escape") {
      window.hwCloseAlbum();
    }
  });
})();
</script>';
    }
}
