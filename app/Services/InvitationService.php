<?php

namespace App\Services;

use App\Models\Ceramonies;
use App\Models\GuestList;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;

class InvitationService
{
    public function sendBulkInvitations(GuestList $guest, array $channels, string $ceremonyNames)
    {
        $message = "Hello {$guest->guest_name}, you are cordially invited to our wedding ceremonies: {$ceremonyNames}. View details here: " . route('host.guestlist.show', $guest->id);

        foreach ($channels as $channel) {
            try {
                if ($channel === 'sms' && $guest->guest_number) {
                    $this->sendSMS($guest);
                }

                if ($channel === 'whatsapp') {
                    $this->sendWhatsApp($guest, $ceremonyNames);
                }

                if ($channel === 'email') {
                    // FIXED: Pass the full $guest model instance object, NOT a string column
                    $this->sendEmail($guest, $ceremonyNames);
                }
            } catch (\Exception $e) {
                Log::error("Failed to send invitation to {$channel} to guest {$guest->id} : " . $e->getMessage());
            }
        }
    }

    public function sendBulkSaveDate(GuestList $guest, array $channels)
    {
        foreach ($channels as $channel) {
            try {
                if ($channel === 'sms' && $guest->guest_number) {
                    $this->sendSaveDateSMS($guest);
                }

                if ($channel === 'whatsapp') {
                    $this->sendSaveDateWhatsApp($guest);
                }

                if ($channel === 'email') {
                    $this->sendSaveDateEmail($guest);
                }
            } catch (\Exception $e) {
                Log::error("Failed to send Save the Date to {$channel} to guest {$guest->id} : " . $e->getMessage());
            }
        }
    }

    protected function sendSaveDateSMS(\App\Models\GuestList $guest)
    {
        try {
            $authKey = env('MSG91_AUTH_KEY');

            $invitation = \App\Models\Invitation::where('host_id', $guest->host_id)->latest()->first();
            if (!$invitation) {
                \Illuminate\Support\Facades\Log::error("SMS Engine Failure: Invitation metadata record missing for Host ID [{$guest->host_id}]");
                return;
            }

            // Note: Change 'Ceremonies' back to 'Ceramonies' if your model filename uses an 'a'
            $ceremony = \App\Models\Ceramonies::where('host_id', $guest->host_id)->latest()->first();
            $weddingDate = $ceremony->ceramony_date ?? $invitation->wedding_date ?? date('d F Y');

            $rawNumber = $guest->guest_number;
            $cleanNumber = preg_replace('/[^0-9]/', '', $rawNumber);
            if (strlen($cleanNumber) === 10) {
                $cleanNumber = '91' . $cleanNumber;
            }

            $relation = strtolower(trim($guest->relation ?? ''));
            $shortLink = route('guest.save_the_date', ['uuid' => $guest->uuid]);

            // 1. Determine who is creating the invitation and put their name first
            if ($relation === 'bride' || $relation === 'groom') {
                // For bride_groom_invit template
                $msg91TemplateId = env('MSG91_FLOW_COUPLE_ID', '6af5626304c11b410c0e9aa5');#
                $smsVariables = [
                    'var1' => $invitation->bride_name ?? 'Bride',
                    'var2' => $invitation->groom_name ?? 'Groom',
                    'var3' => $shortLink,
                ];
            } elseif ($relation === 'bride_parent') {
                // For Invite_Bride template
                $msg91TemplateId = env('MSG91_FLOW_BRIDE_PARENT_ID', '6af42ebe3170d44874004e12');#
                $smsVariables = [
                    'var1' => $invitation->bride_mother_name ?? '',
                    'var2' => $invitation->bride_father_name ?? '',
                    'var3' => $shortLink,
                ];
            } elseif ($relation === 'groom_parent') {
                // For Invite_Groom template
                $msg91TemplateId = env('MSG91_FLOW_GROOM_PARENT_ID', '68a598a35af05446a26303f9');#68a598a35af05446a26303f9
                $smsVariables = [
                    'var1' => $invitation->groom_mother_name ?? '',
                    'var2' => $invitation->groom_father_name ?? '',
                    'var3' => $shortLink,
                ];
            } else {
                return; // Unknown relation, abort
            }

            // Also keep legacy variables just in case the template still uses them
            $smsVariables['inviterName'] = $smsVariables['var1'] . ' & ' . $smsVariables['var2'];
            $smsVariables['weddingDate'] = $weddingDate;
            $smsVariables['shortLink'] = $shortLink;

            $recipient = array_merge(['mobiles' => $cleanNumber], $smsVariables);

            $payload = [
                'template_id' => $msg91TemplateId,
                'short_url'   => 0,
                'recipients'  => [$recipient]
            ];

            $response = \Illuminate\Support\Facades\Http::withHeaders([
                'authkey'      => $authKey,
                'accept'       => 'application/json',
                'content-type' => 'application/json',
            ])->post('https://control.msg91.com/api/v5/flow/', $payload);

            \Illuminate\Support\Facades\Log::info("MSG91 Save the Date SMS Dispatched [Guest ID: {$guest->id}]. HTTP Status Code: " . $response->status());
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Fatal execution runtime failure inside sendSaveDateSMS: " . $e->getMessage());
        }
    }

    protected function sendSaveDateWhatsApp(\App\Models\GuestList $guest)
    {
        $authKey = config('services.msg91.authkey', env('MSG91_AUTH_KEY'));

        $invitation = \App\Models\Invitation::where('host_id', $guest->host_id)->latest()->first();
        if (!$invitation) return;

        $ceremony = \App\Models\Ceramonies::where('host_id', $guest->host_id)->latest()->first();
        $weddingDate = $ceremony->ceramony_date ?? $invitation->wedding_date ?? date('d F Y');

        $shortLink = route('guest.save_the_date', ['uuid' => $guest->uuid]);
        $relation = trim(strtolower($guest->relation ?? ''));

        $rawNumber = $guest->whatsapp_number ?? $guest->guest_number;
        $cleanNumber = preg_replace('/[^0-9]/', '', $rawNumber);
        if (strlen($cleanNumber) === 10) {
            $cleanNumber = '91' . $cleanNumber;
        }
        $venue = $invitation->venue ?? null;

        // Mirror sendEmail logic for variables
        $val1 = '';
        $val2 = '';
        $val3 = '';
        $templateName = '';

        if ($relation === 'bride' || $relation === 'groom') {
            $templateName = 'wed_couple_meta';
            $val1 = !empty($guest->guest_name) ? $guest->guest_name : 'Guest';
            $val2 = !empty($invitation->wedding_date) ? $invitation->wedding_date : 'Our Wedding Day';
            $val3 = !empty($venue->venue_name) ? $venue->venue_name : 'Our Wedding Venue';
        } elseif ($relation === 'groom_parent') {
            $templateName = 'invit_org1';
            $val1 = !empty($invitation->groom_mother_name) ? $invitation->groom_mother_name : 'Mother';
            $val2 = !empty($invitation->groom_father_name) ? $invitation->groom_father_name : 'Father';
            $val3 = !empty($invitation->wedding_date) ? $invitation->wedding_date : 'Our Wedding Day';
        } elseif ($relation === 'bride_parent') {
            $templateName = 'invite_bridemsg';
            $val1 = !empty($invitation->bride_mother_name) ? $invitation->bride_mother_name : 'Mother';
            $val2 = !empty($invitation->bride_father_name) ? $invitation->bride_father_name : 'Father';
            $val3 = !empty($invitation->wedding_date) ? $invitation->wedding_date : 'Our Wedding Day';
        } else {
            return;
        }

        $bodyVariables = [
            'body_1' => ['type' => 'text', 'value' => $val1],
            'body_2' => ['type' => 'text', 'value' => $val2],
            'body_3' => ['type' => 'text', 'value' => $val3],
            'body_4' => ['type' => 'text', 'value' => $shortLink],
        ];

        $payload = [
            'integrated_number' => '919360777089',
            'content_type' => 'template',
            'payload' => [
                'messaging_product' => 'whatsapp',
                'type' => 'template',
                'template' => [
                    'name' => $templateName,
                    'language' => [
                        'code' => 'en',
                        'policy' => 'deterministic'
                    ],
                    'namespace' => 'bc3735fb_a2e9_4e83_8b62_377bca25c09f',
                    'to_and_components' => [
                        [
                            'to' => [$cleanNumber],
                            'components' => $bodyVariables
                        ]
                    ]
                ]
            ]
        ];

        $response = \Illuminate\Support\Facades\Http::withHeaders([
            'Content-Type' => 'application/json',
            'authkey' => $authKey,
        ])->post('https://api.msg91.com/api/v5/whatsapp/whatsapp-outbound-message/bulk/', $payload);

        \Illuminate\Support\Facades\Log::info("MSG91 Save the Date WhatsApp Status for Guest ID [{$guest->id}]: " . $response->status());
        if (!$response->successful()) {
            \Illuminate\Support\Facades\Log::error("MSG91 Save the Date WhatsApp Failure for Guest ID {$guest->id}: " . $response->body());
        }
    }

    protected function sendSaveDateEmail(\App\Models\GuestList $guest)
    {
        try {
            $authKey = env('MSG91_AUTH_KEY');
            $fromEmail = env('MAIL_FROM_ADDRESS');
            $fromName = env('MAIL_FROM_NAME');
            $mailDomain = explode('@', $fromEmail)[1] ?? 'localhost.com';

            $invitation = \App\Models\Invitation::where('host_id', $guest->host_id)->latest()->first();
            if (!$invitation) {
                \Illuminate\Support\Facades\Log::error('Invitation data not found', ['guest_id' => $guest->id]);
                return;
            }

            $ceremony = \App\Models\Ceramonies::where('host_id', $guest->host_id)->latest()->first();
            $weddingDate = $ceremony->ceramony_date ?? $invitation->wedding_date ?? date('d F Y');
            $shortLink = route('guest.save_the_date', ['uuid' => $guest->uuid]);
            $relation = strtolower(trim($guest->relation ?? ''));

            $templateId = '';
            $emailVariables = [];

            if ($relation === 'bride' || $relation === 'groom') {
                $templateId = 'invite_org_6';
                $emailVariables = [
                    'brideName' => $invitation->bride_name ?? '',
                    'groomName' => $invitation->groom_name ?? '',
                    'date' => $weddingDate,
                    'shortLink' => $shortLink,
                ];
            } elseif ($relation === 'groom_parent') {
                $templateId = 'invite_org_4';
                $emailVariables = [
                    'groomMotherName' => $invitation->groom_mother_name ?? '',
                    'groomFatherName' => $invitation->groom_father_name ?? '',
                    'date' => $weddingDate,
                    'shortLink' => $shortLink,
                ];
            } elseif ($relation === 'bride_parent') {
                $templateId = 'invite_org_5';
                $emailVariables = [
                    'brideMotherName' => $invitation->bride_mother_name ?? '',
                    'brideFatherName' => $invitation->bride_father_name ?? '',
                    'date' => $weddingDate,
                    'shortLink' => $shortLink,
                ];
            } else {
                return;
            }

            $payload = [
                'template_id' => $templateId,
                'domain' => $mailDomain,
                'from' => [
                    'name' => $fromName,
                    'email' => $fromEmail,
                ],
                'recipients' => [
                    [
                        'to' => [
                            [
                                'name' => $guest->guest_name,
                                'email' => $guest->guest_email,
                            ]
                        ],
                        'variables' => $emailVariables,
                    ]
                ]
            ];

            $response = \Illuminate\Support\Facades\Http::withHeaders([
                'accept' => 'application/json',
                'content-type' => 'application/json',
                'authkey' => $authKey,
            ])->post('https://control.msg91.com/api/v5/email/send', $payload);

            \Illuminate\Support\Facades\Log::info("MSG91 Save the Date Email Status for Guest ID [{$guest->id}]: " . $response->status());
            if (!$response->successful()) {
                \Illuminate\Support\Facades\Log::error('MSG91 Save the Date Email Failed', ['guest_id' => $guest->id, 'response' => $response->body()]);
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('MSG91 Save the Date Email Exception', ['guest_id' => $guest->id, 'message' => $e->getMessage()]);
        }
    }

    /**
     * Core SMS Engine utilizing the unified MSG91 Flow API endpoint.
     * Backed by hardcoded fallback parameters to guarantee execution if the .env is cached.
     *
     * @param \App\Models\GuestList $guest
     * @return void
     */
    protected function sendSMS(\App\Models\GuestList $guest)
    {
        try {
            $authKey = env('MSG91_AUTH_KEY');

            $invitation = \App\Models\Invitation::where('host_id', $guest->host_id)->latest()->first();
            if (!$invitation) {
                \Illuminate\Support\Facades\Log::error("SMS Engine Failure: Invitation metadata record missing for Host ID [{$guest->host_id}]");
                return;
            }

            // Note: Change 'Ceremonies' back to 'Ceramonies' if your model filename uses an 'a'
            $ceremony = Ceramonies::where('host_id', $guest->host_id)->latest()->first();
            $weddingDate = $ceremony->ceramony_date ?? $invitation->wedding_date ?? date('d F Y');

            $rawNumber = $guest->guest_number;
            $cleanNumber = preg_replace('/[^0-9]/', '', $rawNumber);
            if (strlen($cleanNumber) === 10) {
                $cleanNumber = '91' . $cleanNumber;
            }

            $relation = strtolower(trim($guest->relation ?? ''));
            $shortLink = route('guest.rsvp.portal', ['uuid' => $guest->uuid]);

            // 1. Determine who is creating the invitation and put their name first
            if ($relation === 'bride' || $relation === 'groom') {
                // For bride_groom_invit template
                $msg91TemplateId = env('MSG91_FLOW_COUPLE_ID', '6a17d05b5e19870c280f5242');
                $smsVariables = [
                    'var1' => $invitation->bride_name ?? 'Bride',
                    'var2' => $invitation->groom_name ?? 'Groom',
                    'var3' => $shortLink,
                ];
            } elseif ($relation === 'bride_parent') {
                // For Invite_Bride template
                $msg91TemplateId = env('MSG91_FLOW_BRIDE_PARENT_ID', '68a577370fc63d1e78442d26');
                $smsVariables = [
                    'var1' => $invitation->bride_mother_name ?? '',
                    'var2' => $invitation->bride_father_name ?? '',
                    'var3' => $shortLink,
                ];
            } elseif ($relation === 'groom_parent') {
                // For Invite_Groom template
                $msg91TemplateId = env('MSG91_FLOW_GROOM_PARENT_ID', '68a598a35af05446a26303f9');
                $smsVariables = [
                    'var1' => $invitation->groom_mother_name ?? '',
                    'var2' => $invitation->groom_father_name ?? '',
                    'var3' => $shortLink,
                ];
            } else {
                return; // Unknown relation, abort
            }

            // Also keep legacy variables just in case the template still uses them
            $smsVariables['inviterName'] = $smsVariables['var1'] . ' & ' . $smsVariables['var2'];
            $smsVariables['weddingDate'] = $weddingDate;
            $smsVariables['shortLink'] = $shortLink;

            $recipient = array_merge(['mobiles' => $cleanNumber], $smsVariables);

            $payload = [
                'template_id' => $msg91TemplateId,
                'short_url'   => 0,
                'recipients'  => [$recipient]
            ];

            $response = \Illuminate\Support\Facades\Http::withHeaders([
                'authkey'      => $authKey,
                'accept'       => 'application/json',
                'content-type' => 'application/json',
            ])->post('https://control.msg91.com/api/v5/flow/', $payload);

            \Illuminate\Support\Facades\Log::info("MSG91 API Dispatched [Guest ID: {$guest->id}]. HTTP Status Code: " . $response->status());
            \Illuminate\Support\Facades\Log::info("MSG91 API Response Body: " . $response->body());
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Fatal execution runtime failure inside sendSMS: " . $e->getMessage());
        }
    }

    protected function sendWhatsApp(\App\Models\GuestList $guest, string $ceremonyNames)
    {
        $authKey = config('services.msg91.authkey', env('MSG91_AUTH_KEY'));

        $invitation = \App\Models\Invitation::where('host_id', $guest->host_id)->latest()->first();
        if (!$invitation) return;

        $ceremony = \App\Models\Ceramonies::where('host_id', $guest->host_id)->latest()->first();
        $weddingDate = $ceremony->ceramony_date ?? $invitation->wedding_date ?? date('d F Y');

        $shortLink = route('guest.rsvp.portal', ['uuid' => $guest->uuid]);
        $relation = trim(strtolower($guest->relation ?? ''));

        $rawNumber = $guest->whatsapp_number ?? $guest->guest_number;
        $cleanNumber = preg_replace('/[^0-9]/', '', $rawNumber);
        if (strlen($cleanNumber) === 10) {
            $cleanNumber = '91' . $cleanNumber;
        }
        $venue = $invitation->venue ?? null;

        // Mirror sendEmail logic for variables
        $val1 = '';
        $val2 = '';
        $val3 = '';
        $templateName = '';

        if ($relation === 'bride' || $relation === 'groom') {
            $templateName = 'wed_couple_meta';
            $val1 = !empty($guest->guest_name) ? $guest->guest_name : 'Guest';
            $val2 = !empty($invitation->wedding_date) ? $invitation->wedding_date : 'Our Wedding Day';
            $val3 = !empty($venue->venue_name) ? $venue->venue_name : 'Our Wedding Venue';
        } elseif ($relation === 'groom_parent') {
            $templateName = 'invit_org1';
            $val1 = !empty($invitation->groom_mother_name) ? $invitation->groom_mother_name : 'Mother';
            $val2 = !empty($invitation->groom_father_name) ? $invitation->groom_father_name : 'Father';
            $val3 = !empty($invitation->wedding_date) ? $invitation->wedding_date : 'Our Wedding Day';
        } elseif ($relation === 'bride_parent') {
            $templateName = '';
            $val1 = !empty($invitation->bride_mother_name) ? $invitation->bride_mother_name : 'Mother';
            $val2 = !empty($invitation->bride_father_name) ? $invitation->bride_father_name : 'Father';
            $val3 = !empty($invitation->wedding_date) ? $invitation->wedding_date : 'Our Wedding Day';
        } else {
            return;
        }

        $bodyVariables = [
            'body_1' => ['type' => 'text', 'value' => $val1],
            'body_2' => ['type' => 'text', 'value' => $val2],
            'body_3' => ['type' => 'text', 'value' => $val3],
            'body_4' => ['type' => 'text', 'value' => $shortLink],
        ];

        $payload = [
            'integrated_number' => '919360777089',
            'content_type' => 'template',
            'payload' => [
                'messaging_product' => 'whatsapp',
                'type' => 'template',
                'template' => [
                    'name' => $templateName,
                    'language' => [
                        'code' => 'en',
                        'policy' => 'deterministic'
                    ],
                    'namespace' => 'bc3735fb_a2e9_4e83_8b62_377bca25c09f',
                    'to_and_components' => [
                        [
                            'to' => [$cleanNumber],
                            'components' => $bodyVariables
                        ]
                    ]
                ]
            ]
        ];

        $response = \Illuminate\Support\Facades\Http::withHeaders([
            'Content-Type' => 'application/json',
            'authkey' => $authKey,
        ])->post('https://api.msg91.com/api/v5/whatsapp/whatsapp-outbound-message/bulk/', $payload);

        \Illuminate\Support\Facades\Log::info("MSG91 Log Dispatch Status for Guest ID [{$guest->id}]: " . $response->status());
        \Illuminate\Support\Facades\Log::info("MSG91 Log Response Payload Body text: " . $response->body());

        if (!$response->successful()) {
            \Illuminate\Support\Facades\Log::error("MSG91 WhatsApp Transaction Failure for Guest ID {$guest->id}: " . $response->body());
        }
    }

    protected function sendEmail(\App\Models\GuestList $guest, string $ceremonyNames)
    {
        try {

            /*
        |--------------------------------------------------------------------------
        | MSG91 Configuration
        |--------------------------------------------------------------------------
        */

            $authKey = env('MSG91_AUTH_KEY');

            $fromEmail = env('MAIL_FROM_ADDRESS');

            $fromName = env('MAIL_FROM_NAME');

            $mailDomain = explode('@', $fromEmail)[1] ?? 'localhost.com';

            /*
        |--------------------------------------------------------------------------
        | Fetch Invitation Data
        |--------------------------------------------------------------------------
        */

            $invitation = \App\Models\Invitation::where(
                'host_id',
                $guest->host_id
            )->latest()->first();

            if (!$invitation) {

                Log::error('Invitation data not found', [

                    'guest_id' => $guest->id
                ]);

                return;
            }

            /*
        |--------------------------------------------------------------------------
        | Ceremony Data
        |--------------------------------------------------------------------------
        */

            $ceremony = \App\Models\Ceramonies::where(
                'host_id',
                $guest->host_id
            )->latest()->first();

            /*
        |--------------------------------------------------------------------------
        | Wedding Date
        |--------------------------------------------------------------------------
        */

            $weddingDate = $ceremony->ceramony_date
                ?? $invitation->wedding_date
                ?? date('d F Y');

            /*
        |--------------------------------------------------------------------------
        | RSVP Link
        |--------------------------------------------------------------------------
        */

            $shortLink = route('guest.rsvp.portal', [
                'uuid' => $guest->uuid
            ]);

            /*
        |--------------------------------------------------------------------------
        | Relation
        |--------------------------------------------------------------------------
        */

            $relation = strtolower(trim($guest->relation ?? ''));

            /*
        |--------------------------------------------------------------------------
        | Template Variables
        |--------------------------------------------------------------------------
        */

            $templateId = '';

            $emailVariables = [];

            /*
        |--------------------------------------------------------------------------
        | Bride / Groom Invitation
        |--------------------------------------------------------------------------
        */

            if (
                $relation === 'bride'
                || $relation === 'groom'
            ) {

                $templateId = 'invite_org_6';

                $emailVariables = [

                    'brideName' => $invitation->bride_name ?? '',

                    'groomName' => $invitation->groom_name ?? '',

                    'date' => $weddingDate,

                    'shortLink' => $shortLink,
                ];
            }

            /*
        |--------------------------------------------------------------------------
        | Groom Parents Invitation
        |--------------------------------------------------------------------------
        */ elseif ($relation === 'groom_parent') {

                $templateId = 'invite_org_4';

                $emailVariables = [

                    'groomMotherName'
                    => $invitation->groom_mother_name ?? '',

                    'groomFatherName'
                    => $invitation->groom_father_name ?? '',

                    'date' => $weddingDate,

                    'shortLink' => $shortLink,
                ];
            }

            /*
        |--------------------------------------------------------------------------
        | Bride Parents Invitation
        |--------------------------------------------------------------------------
        */ elseif ($relation === 'bride_parent') {

                $templateId = 'invite_org_5';

                $emailVariables = [

                    'brideMotherName'
                    => $invitation->bride_mother_name ?? '',

                    'brideFatherName'
                    => $invitation->bride_father_name ?? '',

                    'date' => $weddingDate,

                    'shortLink' => $shortLink,
                ];
            }

            /*
        |--------------------------------------------------------------------------
        | Unknown Relation
        |--------------------------------------------------------------------------
        */ else {

                Log::warning('Unknown Relation', [

                    'guest_id' => $guest->id,

                    'relation' => $relation,
                ]);

                return;
            }

            /*
        |--------------------------------------------------------------------------
        | Debug Logs
        |--------------------------------------------------------------------------
        */

            Log::info('MSG91 Final Payload', [

                'guest_id' => $guest->id,

                'relation' => $relation,

                'template_id' => $templateId,

                'variables' => $emailVariables,
            ]);

            /*
        |--------------------------------------------------------------------------
        | Final Payload
        |--------------------------------------------------------------------------
        */

            $payload = [

                'template_id' => $templateId,

                'domain' => $mailDomain,

                'from' => [

                    'name' => $fromName,

                    'email' => $fromEmail,
                ],

                'recipients' => [

                    [

                        'to' => [

                            [

                                'name' => $guest->guest_name,

                                'email' => $guest->guest_email,
                            ]
                        ],

                        'variables' => $emailVariables,
                    ]
                ]
            ];

            /*
        |--------------------------------------------------------------------------
        | Send Email
        |--------------------------------------------------------------------------
        */

            $response = \Illuminate\Support\Facades\Http::withHeaders([

                'accept' => 'application/json',

                'content-type' => 'application/json',

                'authkey' => $authKey,

            ])->post(
                'https://control.msg91.com/api/v5/email/send',
                $payload
            );

            /*
        |--------------------------------------------------------------------------
        | Response Logs
        |--------------------------------------------------------------------------
        */

            Log::info(
                "MSG91 Email Status for Guest ID [{$guest->id}]: "
                    . $response->status()
            );

            Log::info(
                "MSG91 Email Response Body: "
                    . $response->body()
            );

            /*
        |--------------------------------------------------------------------------
        | Failure Logs
        |--------------------------------------------------------------------------
        */

            if (!$response->successful()) {

                Log::error('MSG91 Email Failed', [

                    'guest_id' => $guest->id,

                    'response' => $response->body(),
                ]);
            }
        } catch (\Exception $e) {

            Log::error('MSG91 Email Exception', [

                'guest_id' => $guest->id,

                'message' => $e->getMessage(),

                'line' => $e->getLine(),

                'file' => $e->getFile(),
            ]);
        }
    }

    public function sendBulkReminders(GuestList $guest, array $channels, string $ceremonyNames = '', string $mediaType = 'image'): bool
    {
        $anySuccess = false;

        foreach ($channels as $channel) {
            try {
                if ($channel === 'sms' && $guest->guest_number) {
                    $this->sendReminderSMS($guest, $ceremonyNames);
                    $anySuccess = true;
                }

                if ($channel === 'whatsapp') {
                    if ($this->sendReminderWhatsApp($guest, $mediaType)) {
                        $anySuccess = true;
                    }
                }

                if ($channel === 'email' && $guest->guest_email) {
                    $this->sendReminderEmail($guest, $ceremonyNames);
                    $anySuccess = true;
                }
            } catch (\Exception $e) {
                Log::error("Failed to send reminder via {$channel} to guest {$guest->id}: " . $e->getMessage());
            }
        }

        return $anySuccess;
    }

    protected function sendReminderSMS(GuestList $guest, string $ceremonyNames)
    {
        // TODO: Apply reminder SMS template here when provided.
        // For now, just logging the action.
        \Illuminate\Support\Facades\Log::info("sendReminderSMS triggered for Guest ID {$guest->id}");
    }

    protected function sendReminderWhatsApp(\App\Models\GuestList $guest, string $mediaType = 'image'): bool
    {
        \Illuminate\Support\Facades\Log::info("sendReminderWhatsApp started for Guest ID {$guest->id} ({$mediaType})");
        $authKey = env('MSG91_AUTH_KEY');
        $rawNumber = $guest->whatsapp_number ?? $guest->guest_number;
        
        if (empty($rawNumber)) {
            \Illuminate\Support\Facades\Log::warning("Guest {$guest->id} has no phone number.");
            return false;
        }

        $cleanNumber = preg_replace('/[^0-9]/', '', $rawNumber);
        if (strlen($cleanNumber) === 10) {
            $cleanNumber = '91' . $cleanNumber;
        }

        $invitation = \App\Models\Invitation::with('venue')->where('host_id', $guest->host_id)->latest()->first();
        if (!$invitation) {
            \Illuminate\Support\Facades\Log::error("No invitation found for Host ID {$guest->host_id}");
            return false;
        }

        $weddingDateString = $invitation->wedding_date ?? null;
        if ($weddingDateString) {
            $weddingDate = \Carbon\Carbon::parse($weddingDateString)->startOfDay();
            $today = \Carbon\Carbon::now()->startOfDay();
            $daysRemaining = (int) $today->diffInDays($weddingDate, false);
            if ($daysRemaining < 0) {
                $daysRemaining = 0;
            }
            $daysText = $daysRemaining > 1 ? $daysRemaining . ' days' : $daysRemaining . ' day';
        } else {
            $daysText = 'a few days';
        }

        $host = \App\Models\Host::find($guest->host_id);
        $isVideo = ($mediaType === 'video');

        if ($isVideo) {
            $mediaPath = $host ? $host->reminder_video : null;
            $mediaUrl = $mediaPath ? rtrim(env('APP_URL'), '/') . '/storage/' . ltrim($mediaPath, '/') : '';
            if (empty($mediaUrl) || str_contains($mediaUrl, 'localhost') || str_contains($mediaUrl, '127.0.0.1')) {
                $mediaUrl = 'https://www.w3schools.com/html/mov_bbb.mp4';
            }
            $templateName = env('MSG91_REMINDER_VIDEO_TEMPLATE', 'remin_der_video');
            $headerType = 'video';
        } else {
            $mediaPath = $host ? $host->reminder_image : null;
            $mediaUrl = $mediaPath ? rtrim(env('APP_URL'), '/') . '/storage/' . ltrim($mediaPath, '/') : 'https://picsum.photos/600/400';
            if (str_contains($mediaUrl, 'localhost') || str_contains($mediaUrl, '127.0.0.1')) {
                $mediaUrl = 'https://picsum.photos/600/400';
            }
            $templateName = env('MSG91_REMINDER_IMAGE_TEMPLATE', 'remin_der');
            $headerType = 'image';
        }

        $venueName = $invitation->venue ? $invitation->venue->venue_name : 'Our Wedding Venue';
        $venueUrl = $invitation->venue ? $invitation->venue->location_map : env('APP_URL');

        $relation = trim(strtolower($guest->relation ?? ''));

        $brideName = $invitation->bride_name ?? 'Bride';
        $groomName = $invitation->groom_name ?? 'Groom';

        if ($relation === 'bride' || $relation === 'bride_parent') {
            $var2 = $brideName;
            $var3 = $groomName;
        } else {
            $var2 = $groomName;
            $var3 = $brideName;
        }

        $safeVar2 = !empty($var2) ? (string)$var2 : 'Guest';
        $safeVar3 = !empty($var3) ? (string)$var3 : 'Guest';
        $safeVenueName = !empty($venueName) ? (string)$venueName : 'Wedding Venue';
        $safeVenueUrl = !empty($venueUrl) ? (string)$venueUrl : 'https://maps.google.com';

        $payload = [
            'integrated_number' => '919360777089',
            'content_type' => 'template',
            'payload' => [
                'messaging_product' => 'whatsapp',
                'type' => 'template',
                'template' => [
                    'name' => $templateName,
                    'language' => ['code' => 'en', 'policy' => 'deterministic'],
                    'namespace' => 'bc3735fb_a2e9_4e83_8b62_377bca25c09f',
                    'to_and_components' => [
                        [
                            'to' => [$cleanNumber],
                            'components' => [
                                'header_1' => [
                                    'type' => $headerType,
                                    'value' => $mediaUrl
                                ],
                                'body_var_1' => ['type' => 'text', 'value' => (string)$daysText, 'parameter_name' => 'var_1'],
                                'body_var_2' => ['type' => 'text', 'value' => $safeVar2, 'parameter_name' => 'var_2'],
                                'body_var_3' => ['type' => 'text', 'value' => $safeVar3, 'parameter_name' => 'var_3'],
                                'body_var_4' => ['type' => 'text', 'value' => $safeVenueName, 'parameter_name' => 'var_4'],
                                'body_var_5' => ['type' => 'text', 'value' => $safeVenueUrl, 'parameter_name' => 'var_5'],
                            ]
                        ]
                    ]
                ]
            ]
        ];

        $response = Http::withHeaders([
            'Content-Type' => 'application/json',
            'authkey' => $authKey,
        ])->post('https://api.msg91.com/api/v5/whatsapp/whatsapp-outbound-message/bulk/', $payload);

        Log::info("MSG91 Payload: ", $payload);
        Log::info("MSG91 Response: " . $response->body());

        return $response->successful();
    }

    protected function sendReminderEmail(GuestList $guest, string $ceremonyNames)
    {
        // TODO: Apply reminder Email template here when provided.
        // For now, just logging the action.
        \Illuminate\Support\Facades\Log::info("sendReminderEmail triggered for Guest ID {$guest->id}");
    }
}
