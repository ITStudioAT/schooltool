<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\EmailAliasResolver;
use App\Services\PrintRegisterService;
use App\Services\RegisterService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

class PrintRegisterSupervisorJob implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(public $user, public $data)
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $user = User::query()->findOrFail($this->user->getKey());
        $register = (new RegisterService)->findViewableBy($user, (int) $this->data['register_id']);

        $service = new PrintRegisterService;
        $path = $service->printSupervisor($register);

        $school = $user->selectedSchool;

        $email = [
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school['long_name'],
            'logo' => asset('/storage/images/'.$school['logo']),
            'subject' => $register->name.': Pdf-Datei (Betreuer)',
            'markdown' => 'mails.admin.sendPrint',
        ];

        Notification::route('mail', EmailAliasResolver::resolveConfigured($user->email))
            ->notify(new StandardEmail(
                $email,
                [
                    $path,
                ]
            ));
    }
}
