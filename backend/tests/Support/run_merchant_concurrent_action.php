<?php

declare(strict_types=1);

use App\Models\Merchant;
use App\Models\MerchantInvitation;
use App\Models\User;
use App\Services\Dashboard\MerchantInvitationService;
use App\Services\Dashboard\MerchantTeamService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argc < 7) {
    exit(2);
}

$action = $argv[1];
$actorId = (int) $argv[2];
$merchantPublicId = $argv[3];
$target = $argv[4];
$readyPath = $argv[5];
$releasePath = $argv[6];

file_put_contents($readyPath, 'ready');
while (! file_exists($releasePath)) {
    usleep(1000);
}

$actor = User::query()->findOrFail($actorId);
$merchant = Merchant::query()->where('public_id', $merchantPublicId)->firstOrFail();

try {
    if ($action === 'transfer') {
        app(MerchantTeamService::class)->transferOwnership(
            $actor,
            $merchant,
            User::query()->findOrFail((int) $target),
        );
    } elseif ($action === 'leave') {
        app(MerchantTeamService::class)->leave($actor, $merchant);
    } elseif ($action === 'remove') {
        app(MerchantTeamService::class)->removeMember(
            $actor,
            $merchant,
            User::query()->findOrFail((int) $target),
        );
    } elseif ($action === 'accept') {
        $token = stream_get_contents(STDIN);
        $invitation = MerchantInvitation::query()
            ->where('public_id', $target)
            ->where('merchant_id', $merchant->getKey())
            ->firstOrFail();

        app(MerchantInvitationService::class)->accept($actor, $merchant, $invitation, $token);
    } else {
        exit(2);
    }

    echo json_encode(['result' => 'accepted'], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    $errorCode = match (true) {
        property_exists($exception, 'errorCode') => (string) $exception->errorCode,
        $exception instanceof AuthorizationException => 'permission_denied',
        default => 'unexpected_error',
    };
    echo json_encode(['result' => 'conflict', 'code' => $errorCode], JSON_THROW_ON_ERROR);
}
