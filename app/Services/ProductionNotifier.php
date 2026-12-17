<?php

namespace App\Services;

use App\ProductionJob;
use App\ProductionJobAssignment;
use App\ProductionStageEmployee;
use App\User;
use App\Utils\Util;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProductionNotifier
{
    public function __construct(private WhatsappService $whatsapp) {}

    public static function normalizePhone(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number);

        if (strlen($digits) === 10 && str_starts_with($digits, '0')) {
            $digits = '94' . substr($digits, 1);
        }

        return $digits;
    }

    /**
     * Enable login and return fresh plaintext credentials for WhatsApp delivery.
     */
    public function issueLoginCredentials(User $user, int $businessId): array
    {
        $util = app(Util::class);
        $plainPassword = Str::upper(Str::random(4)) . Str::lower(Str::random(2)) . random_int(10, 99);

        $updates = [
            'allow_login' => 1,
            'password'    => Hash::make($plainPassword),
        ];

        if (empty($user->username)) {
            $refCount = $util->setAndGetReferenceCount('username', $businessId);
            $username = $util->generateReferenceNumber('username', $refCount, $businessId);
            $ext      = $util->getUsernameExtension();
            if (! empty($ext)) {
                $username .= $ext;
            }
            $updates['username'] = $username;
        }

        $user->update($updates);
        $user->refresh();

        return [
            'username' => $user->username,
            'password' => $plainPassword,
        ];
    }

    public function notifyTeamMemberCredentials(
        ProductionStageEmployee $assignment,
        string $stage,
        array $credentials,
        string $whatsappNumber
    ): array {
        $phone = self::normalizePhone($whatsappNumber);
        if (strlen($phone) < 9) {
            return ['success' => false, 'message' => 'Invalid WhatsApp number.'];
        }

        $assignment->loadMissing('user');
        $message = $this->buildTeamCredentialsMessage($assignment->user, $stage, $credentials);

        $result = $this->whatsapp->sendMessage($phone, $message);

        if (empty($result['success'])) {
            Log::warning("ProductionNotifier: failed to send login credentials to {$phone} for user {$assignment->user_id}");
        }

        return $result;
    }

    /** Somebody who already has a login joins another section. */
    public function notifyTeamMemberAdded(ProductionStageEmployee $assignment, string $stage, string $whatsappNumber): array
    {
        $stageLabel = ProductionJob::allStages()[$stage] ?? ucfirst($stage);
        $message = implode("\n", [
            '👋 *Production Team Assignment*', '',
            'Hello ' . ProductionJobAssignment::userDisplayName($assignment->user) . ',', '',
            'You have been added to the *' . $stageLabel . '* section. Sign in with your usual username and password.', '',
            route('production.section', $stage),
        ]);

        return $this->whatsapp->sendMessage(self::normalizePhone($whatsappNumber), $message);
    }

    public function buildTeamCredentialsMessage(User $user, string $stage, array $credentials): string
    {
        $stageLabel    = ProductionJob::allStages()[$stage] ?? ucfirst($stage);
        $name          = trim(($user->surname ?? '') . ' ' . ($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
        $name          = $name ?: ($user->username ?? 'Team Member');
        $loginUrl      = url('/login');
        $dashboardUrl  = url(route('production.section', $stage, false));

        $lines = [
            '👋 *Production Team Assignment*',
            '',
            'Hello ' . $name . ',',
            '',
            'You have been added to the *' . $stageLabel . '* section.',
            '',
            '*Login Credentials:*',
            'Username: ' . ($credentials['username'] ?? ''),
            'Password: ' . ($credentials['password'] ?? ''),
            'Login URL: ' . $loginUrl,
            '',
            '*Your Section Dashboard:*',
            $dashboardUrl,
            '',
            'Sign in and open your section dashboard to view and work on jobs in your section only.',
        ];

        return implode("\n", $lines);
    }

    /** The people assigned to the job in this section, otherwise the whole section. */
    public function notifyStageTeam(string $stage, ProductionJob $job, ?string $sentBackReason = null): void
    {
        if ($stage === 'completed') {
            return;
        }

        $job->loadMissing('assignments');
        $assignedUserIds = $job->assignments->where('stage', $stage)->whereIn('user_id', ProductionStageEmployee::activeIds($stage))->pluck('user_id');

        if ($assignedUserIds->isNotEmpty()) {
            $recipients = ProductionStageEmployee::where('stage', $stage)
                ->whereIn('user_id', $assignedUserIds)
                ->whereNotNull('whatsapp_number')
                ->where('whatsapp_number', '!=', '')
                ->get();
        } else {
            $recipients = ProductionStageEmployee::where('stage', $stage)
                ->whereNotNull('whatsapp_number')
                ->where('whatsapp_number', '!=', '')
                ->get();
        }

        if ($recipients->isEmpty()) {
            Log::info("ProductionNotifier: no section head or WhatsApp numbers for stage [{$stage}] job [{$job->job_number}]");
            return;
        }

        $message = $this->buildJobMessage($job, $stage, $sentBackReason);
        $sentTo  = [];

        foreach ($recipients as $member) {
            $phone = self::normalizePhone($member->whatsapp_number);
            if (strlen($phone) < 9 || in_array($phone, $sentTo, true)) {
                continue;
            }

            $result = $this->whatsapp->sendMessage($phone, $message);
            $sentTo[] = $phone;

            if (empty($result['success'])) {
                Log::warning("ProductionNotifier: failed to notify {$phone} for job {$job->job_number}");
            }
        }
    }

    /** Job details to one person it was given to. */
    public function notifyPerson(int $userId, string $stage, ProductionJob $job): void
    {
        $user  = User::find($userId);
        $phone = $user ? self::normalizePhone((string) $this->staffNumber($user)) : '';
        if (strlen($phone) >= 9) {
            $this->whatsapp->sendMessage($phone, $this->buildJobMessage($job, $stage));
        }
    }

    public function tellPerson(int $userId, string $text): void
    {
        $user  = User::find($userId);
        $phone = $user ? self::normalizePhone((string) $this->staffNumber($user)) : '';
        if (strlen($phone) >= 9) {
            $this->whatsapp->sendMessage($phone, $text);
        }
    }

    public function tellManagers(string $text): void
    {
        foreach ($this->managerNumbers(0) as $phone) {
            $this->whatsapp->sendMessage($phone, $text);
        }
    }

    /** Tell the Production Managers, except the one who did it. */
    public function notifyManagers(string $heading, ProductionJob $job, string $text, int $byUserId, ?string $url = null): void
    {
        $message = implode("\n", [
            $heading, '',
            '*Job No:* ' . $job->job_number,
            '*Customer:* ' . $job->customer_name,
            '*Title:* ' . $job->title,
            '*Section:* ' . (ProductionJob::allStages()[$job->current_stage] ?? $job->current_stage),
            '', $text, '',
            'By: ' . ProductionJobAssignment::userDisplayName(User::find($byUserId)),
            $url ?: route('production.show', $job),
        ]);
        foreach ($this->managerNumbers($byUserId) as $phone) {
            $this->whatsapp->sendMessage($phone, $message);
        }
    }

    /** Numbers from the production settings, otherwise the phones of the users with the manager permission. */
    private function managerNumbers(int $exceptUserId): array
    {
        $numbers = preg_split('/[,;\r\n]+/', (string) ProductionFlow::settings()['manager_numbers'], -1, PREG_SPLIT_NO_EMPTY);
        if (! $numbers) {
            $numbers = User::permission('production.manager')->where('id', '!=', $exceptUserId)->get()
                ->map(fn ($user) => $this->staffNumber($user))->filter()->all();
        }
        $numbers = array_map([self::class, 'normalizePhone'], $numbers);

        return array_values(array_unique(array_filter($numbers, fn ($number) => strlen($number) >= 9)));
    }

    private function staffNumber(User $user): ?string
    {
        return ProductionStageEmployee::where('user_id', $user->id)->whereNotNull('whatsapp_number')
            ->where('whatsapp_number', '!=', '')->value('whatsapp_number') ?: ($user->whatsapp_number ?: $user->contact_number);
    }

    public function notifyRequester(int $userId, ProductionJob $job, string $what, bool $approved, ?string $note): void
    {
        $user  = User::find($userId);
        $phone = $user ? self::normalizePhone((string) $this->staffNumber($user)) : '';
        if (strlen($phone) < 9) {
            return;
        }
        $lines = [
            $approved ? '✅ *Request approved*' : '❌ *Request rejected*', '',
            '*Job No:* ' . $job->job_number,
            '*Title:* ' . $job->title,
            '*Request:* ' . $what,
        ];
        if ($note) {
            $lines[] = '*Note:* ' . $note;
        }
        $lines[] = '';
        $lines[] = route('production.show', $job);
        $this->whatsapp->sendMessage($phone, implode("\n", $lines));
    }

    public function notifyCustomerReady(ProductionJob $job, ?array $due): array
    {
        $lines = ['Your order is *ready*. ✅'];
        if ($due && $due['due'] > 0) {
            $lines[] = '';
            $lines[] = '*Invoice:* ' . $due['invoice_no'];
            $lines[] = '*Balance to pay:* Rs. ' . number_format($due['due'], 2);
        }
        $lines[] = '';
        $lines[] = 'Please contact us to collect it or to arrange delivery.';

        return $this->sendToCustomer($job, $lines);
    }

    /** The job is past the due date: say sorry, and give the link to follow it. */
    public function notifyCustomerDelay(ProductionJob $job, ?string $link): array
    {
        $lines = ['We are sorry, your order is taking *longer than planned*. ⏳', '', 'We are working on it and will tell you as soon as it is ready.'];
        if ($link) {
            $lines[] = '';
            $lines[] = 'See where it is now:';
            $lines[] = $link;
        }

        return $this->sendToCustomer($job, $lines);
    }

    public function notifyCustomerOut(ProductionJob $job): array
    {
        return $this->sendToCustomer($job, ['Your order has been *handed over*. 🚚', '', 'Thank you for choosing PrintWorks!']);
    }

    private function sendToCustomer(ProductionJob $job, array $lines): array
    {
        $phone = self::normalizePhone((string) ($job->customer_phone ?? ''));
        if (strlen($phone) < 9) {
            return ['success' => false, 'message' => 'No customer phone number.'];
        }
        $head = [
            '🖨️ *PrintWorks*', '',
            'Hello ' . ($job->customer_name ?: 'Customer') . ',', '',
            '*Job:* ' . $job->title,
            '*Job No:* ' . $job->job_number,
        ];
        // Only some of the order: say which items.
        if ($job->items->isNotEmpty() && ($job->parent_job_id || $job->parts()->exists())) {
            $head[] = '*Items:* ' . $job->items->map(fn ($item) => $item->label())->implode(', ');
        }

        return $this->whatsapp->sendMessage($phone, implode("\n", array_merge($head, [''], $lines)));
    }

    public function buildJobMessage(ProductionJob $job, string $stage, ?string $sentBackReason = null): string
    {
        $stageLabel     = ProductionJob::allStages()[$stage] ?? ucfirst($stage);
        $viewUrl        = url(route('production.show', $job, false));
        $dashboardUrl   = url(route('production.section', $stage, false));

        $lines = [
            $sentBackReason ? '↩️ *Job sent back*' : '🖨️ *New Production Job*',
            '',
            '*Job No:* ' . $job->job_number,
            '*Customer:* ' . $job->customer_name,
            '*Title:* ' . $job->title,
            '*Section:* ' . $stageLabel,
        ];

        if ($sentBackReason) {
            $lines[] = '*Reason:* ' . $sentBackReason;
        }

        if ($job->customer_phone) {
            $lines[] = '*Phone:* ' . $job->customer_phone;
        }

        if ($job->priority) {
            $lines[] = '*Priority:* ' . ucfirst($job->priority);
        }

        if ($job->due_date) {
            $lines[] = '*Due Date:* ' . $job->due_date->format('Y-m-d');
        }

        if ($job->description) {
            $lines[] = '';
            $lines[] = '*Details:*';
            $lines[] = $job->description;
        }

        if ($job->google_drive_url) {
            $lines[] = '';
            $lines[] = '*Google Drive:*';
            $lines[] = $job->google_drive_url;
        }

        $lines[] = '';
        $lines[] = ($sentBackReason ? 'This job came back to your section.' : 'A new job has arrived in your section.') . ' Open your dashboard:';
        $lines[] = $dashboardUrl;
        $lines[] = '';
        $lines[] = 'View job details:';
        $lines[] = $viewUrl;

        return implode("\n", $lines);
    }

    public function notifyCustomerJobStarted(ProductionJob $job): array
    {
        $phone = self::normalizePhone((string) ($job->customer_phone ?? ''));
        if (strlen($phone) < 9) {
            Log::info("ProductionNotifier: no customer phone for job [{$job->job_number}]");

            return ['success' => false, 'message' => 'No customer phone number.'];
        }

        $message = $this->buildCustomerStartMessage($job);
        $result  = $this->whatsapp->sendMessage($phone, $message);

        if (empty($result['success'])) {
            Log::warning("ProductionNotifier: failed to notify customer {$phone} for job {$job->job_number}");
        }

        return $result;
    }

    public function buildCustomerStartMessage(ProductionJob $job): string
    {
        $lines = [
            '🖨️ *PrintWorks — Job Started*',
            '',
            'Hello ' . ($job->customer_name ?: 'Customer') . ',',
            '',
            'Your production job has been *started*.',
            '',
            '*Job:* ' . $job->title,
            '*Job No:* ' . $job->job_number,
        ];

        if ($job->due_date) {
            $lines[] = '*Expected by:* ' . $job->due_date->format('d M Y');
        }

        $link = CustomerTracking::link($job);
        if ($link) {
            $lines[] = '';
            $lines[] = 'See where your job is at any time:';
            $lines[] = $link;
        }

        $lines[] = '';
        $lines[] = 'We will keep you updated on the progress. Thank you for choosing PrintWorks!';

        return implode("\n", $lines);
    }
}
