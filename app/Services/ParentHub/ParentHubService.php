<?php

namespace App\Services\ParentHub;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ParentHubService
{
    /**
     * The code the Parent Hub gave this institute (INS0001...). The hub
     * makes it from the web address on the first parenthub:register; it is
     * kept here (app_settings), not typed in .env.
     */
    public const CODE_KEY = 'parent_hub_institute_code';

    public static function savedCode(): ?string
    {
        $code = \App\Models\AppSetting::get(self::CODE_KEY);

        return filled($code) ? (string) $code : null;
    }

    /** The code the hub sent back last time (null before the first register) */
    public ?string $lastCode = null;

    public function registerStudent(
        string $username,
        string $studentCustomId
    ): bool {

        try {

            $response = Http::timeout(10)
                ->post(
                    rtrim(
                        config('services.parent_hub.url'),
                        '/'
                    ) . '/register-student',
                    [

                        'secret_key' =>
                        config('services.parent_hub.secret'),

                        'username' => $username,

                        'student_custom_id' =>
                        $studentCustomId,

                        // the hub finds the institute by its web address
                        'api_url' => rtrim((string) config('app.url'), '/'),

                        'institute_code' => self::savedCode(),

                        'status' => true,
                    ]
                );

            if (!$response->successful()) {

                Log::error(
                    'Parent Hub Register Failed',
                    [
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]
                );

                return false;
            }

            return true;
        } catch (\Throwable $e) {

            Log::error(
                'Parent Hub Register Error',
                [
                    'message' => $e->getMessage(),
                    'username' => $username,
                ]
            );

            return false;
        }
    }
    public function registerInstitute(): bool
    {
        try {

            $response = Http::timeout(10)
                ->post(
                    rtrim(
                        config('services.parent_hub.url'),
                        '/'
                    ) . '/register-institute',
                    [

                        'secret_key' =>
                        config('services.parent_hub.secret'),

                        // null the first time: the hub gives the code and it is saved
                        'institute_code' => self::savedCode(),

                        'institute_name' =>
                        config('services.institute.name') ?: config('app.name'),

                        'api_url' =>
                        rtrim((string) config('app.url'), '/'),

                        'contact_email' =>
                        config('services.institute.contact_email'),

                        'contact_mobile' =>
                        config('services.institute.contact_mobile'),

                        'app_version' =>
                        config('app.version'),


                    ]
                );

            if (!$response->successful()) {

                Log::error(
                    'Parent Hub Registration Failed',
                    [
                        'status' => $response->status(),
                        'body' => $response->body(),
                    ]
                );

                return false;
            }

            $code = $response->json('data.code');
            if (filled($code)) {
                $this->lastCode = (string) $code;
                if ($code !== self::savedCode()) {
                    \App\Models\AppSetting::put(self::CODE_KEY, (string) $code);
                }
            }

            return true;
        } catch (\Throwable $e) {

            Log::error(
                'Institute Registration Failed',
                [
                    'message' => $e->getMessage(),
                ]
            );

            return false;
        }
    }
}
