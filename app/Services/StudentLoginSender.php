<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Student;
use App\Models\StudentPortalLogin;
use App\Services\ParentHub\ParentHubService;
use App\Support\StudentLoginSms;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * "Send login details" on a student's page: registers the student in the
 * Parent Hub, gives the Parent App login a new password and sends
 * username + password to the guardian mobile.
 */
class StudentLoginSender
{
    private ParentHubService $parentHub;
    private SmsService $sms;

    public function __construct(ParentHubService $parentHub, SmsService $sms)
    {
        $this->parentHub = $parentHub;
        $this->sms = $sms;
    }

    /**
     * @throws DomainException
     */
    public function send(Student $student): string
    {
        $mobile = trim((string) $student->guardian_mobile);

        if ($mobile === '') {
            throw new DomainException('This student has no guardian mobile number. Add it first.');
        }

        if (!$student->is_active) {
            throw new DomainException('This student is not active.');
        }

        if (blank(config('services.parent_hub.url')) || blank(config('services.parent_hub.secret'))) {
            throw new DomainException('The Parent Hub is not set up on this system (PARENT_HUB_URL / PARENT_HUB_SECRET).');
        }

        // the hub must know the student, or the login cannot work
        if (!$this->parentHub->registerStudent($student->custom_id, $student->custom_id)) {
            throw new DomainException('The Parent Hub could not be reached. Nothing was changed. Please try again.');
        }

        $password = StudentLoginSms::newPassword();

        DB::transaction(function () use ($student, $password) {
            $login = StudentPortalLogin::query()->firstOrNew(['student_id' => $student->id]);
            $login->fill([
                'username' => $student->custom_id,
                'is_verified' => true,
                'is_active' => true,
            ]);
            $login->password = $password;   // hashed by the model
            $login->save();
        });

        $result = $this->sms->sendSms($mobile, StudentLoginSms::message($student->custom_id, $password));

        ActivityLog::create([
            'table_name' => 'student_portal_logins',
            'record_id' => $student->id,
            'action' => 'login_details_sent',
            'old_values' => null,
            'new_values' => ['username' => $student->custom_id, 'sms' => (bool) ($result['success'] ?? false)],
            'user_id' => auth()->id(),
        ]);

        if (!($result['success'] ?? false)) {
            throw new DomainException('The new password is saved, but the SMS could not be sent. Check the SMS account and press the button again.');
        }

        return 'Login details sent to the guardian mobile (ending ' . substr(preg_replace('/\D/', '', $mobile), -3) . ').';
    }
}
