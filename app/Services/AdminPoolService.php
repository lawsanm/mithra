<?php

declare(strict_types=1);

/** Admin-side coordination for the Reserve Pool and Sponsor Liaison. */
final class AdminPoolService
{
    public function __construct(
        private PDO $pdo,
        private PointPool $pools,
        private User $users,
        private Notification $notifications
    ) {
    }

    /** Notify every active Sponsor Liaison that the Admin requests a Reserve review. */
    public function notifyLiaisons(): string
    {
        $liaisonIds = $this->users->activeLiaisonIds();

        if ($liaisonIds === []) {
            throw ValidationException::field('form', 'There is no active Sponsor Liaison to notify.');
        }

        $reserveBalance = $this->pools->balance('reserve');

        Database::transaction($this->pdo, function () use ($liaisonIds, $reserveBalance): void {
            foreach ($liaisonIds as $liaisonId) {
                $this->notifications->push($liaisonId, 'account_notice', [
                    'title' => 'Reserve Pool review requested',
                    'detail' => sprintf(
                        'The Admin requests a Reserve Pool top-up review. Current reserve balance: %s pts.',
                        number_format($reserveBalance)
                    ),
                    'icon' => 'alert-triangle',
                    'href' => '/sponsor-liaison/points-pool',
                ]);
            }
        });

        return sprintf(
            'Reserve Pool review request sent to %d active Sponsor Liaison account%s.',
            count($liaisonIds),
            count($liaisonIds) === 1 ? '' : 's'
        );
    }
}
