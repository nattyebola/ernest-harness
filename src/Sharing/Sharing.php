<?php

declare(strict_types=1);

namespace App\Sharing;

use App\Entity\SharingSetting;
use App\Entity\User;
use App\Model\ConnectorType;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\OpenRouter\OpenRouterBilling;
use App\OpenRouter\OpenRouterModelList;
use App\OpenRouter\OpenRouterPricing;
use App\Repository\ModelCallRepository;
use App\Repository\SharingSettingRepository;
use App\Repository\UserRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The accounts share paid model calls: limits in tokens, so that everyone sees
 * what they take from a common envelope; costs stay shown in dollars elsewhere.
 *
 *  - an envelope of tokens per calendar month (UTC, like OpenRouter), split between the accounts that may use a
 *    paid model, in proportion to their shares (User::$tokenShares: equal parts by default);
 *  - a budget per turn (a model that loops stops long before the account's share is gone);
 *  - a safety net in dollars for the whole harness (real price), since tokens do not bound dollars when the
 *    admin picks a dearer model.
 *
 * Tokens = sent + received, cached included, from ModelCall: only calls billed through OpenRouter are counted.
 */
final readonly class Sharing
{
    /** Window of the average token price (TokenPrice::AVERAGE). */
    private const string PRICE_WINDOW = '-30 days';

    /**
     * @param array{monthly_tokens: int, turn_tokens: int, monthly_dollars: float} $defaults
     */
    public function __construct(
        private SharingSettingRepository $settings,
        private ModelCallRepository $calls,
        private UserRepository $users,
        private ModelCatalog $catalog,
        private ModelAvailability $availability,
        private OpenRouterBilling $billing,
        private ClockInterface $clock,
        private OpenRouterModelList $models,
        #[Autowire(param: 'app.sharing')]
        private array $defaults,
    ) {
    }

    public function limits(): Limits
    {
        $setting = $this->settings->current();

        return $setting instanceof SharingSetting
            ? new Limits($setting->getMonthlyTokens(), $setting->getTurnTokens(), $setting->getMonthlyDollars(), $setting)
            : new Limits($this->defaults['monthly_tokens'], $this->defaults['turn_tokens'], $this->defaults['monthly_dollars'], null);
    }

    /**
     * Start of the current calendar month, UTC: one period for every account.
     */
    public function monthStart(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify('first day of this month midnight');
    }

    /**
     * True for a model that costs money (any model not marked local; an unknown one counts as paid).
     */
    public function isPaid(?string $agent): bool
    {
        return null === $agent || !$this->catalog->has($agent) || !$this->catalog->isLocal($agent);
    }

    /**
     * An account takes part in the envelope when it may use at least one paid model.
     */
    public function takesPart(User $user): bool
    {
        return array_any($this->catalog->names(), fn (string $name): bool => !$this->catalog->isLocal($name) && $this->availability->isAllowedFor($user, $name));
    }

    /**
     * Every account of the envelope, its share and what it used this month (admin page).
     *
     * @return list<AccountShare> in email order
     */
    public function accounts(): array
    {
        $participants = array_values(array_filter($this->users->findBy([], ['email' => 'ASC']), $this->takesPart(...)));
        $envelope = $this->limits()->monthlyTokens;
        $totalShares = array_sum(array_map(static fn (User $user): int => $user->getTokenShares(), $participants));
        $usage = $this->calls->usageByAccountSince($this->monthStart());

        return array_map(fn (User $user): AccountShare => new AccountShare(
            $user,
            $totalShares > 0 ? intdiv($envelope * $user->getTokenShares(), $totalShares) : 0,
            $usage[(int) $user->getId()]['tokens'] ?? 0,
            $this->billing->real($usage[(int) $user->getId()]['cost'] ?? 0.0),
        ), $participants);
    }

    /**
     * The account's share and the whole envelope's use this month; null when the account takes no part (local models
     * only).
     */
    public function statusOf(User $user): ?ShareStatus
    {
        if (!$this->takesPart($user)) {
            return null;
        }
        $accounts = $this->accounts();
        $mine = array_find($accounts, static fn (AccountShare $account): bool => $account->user->getId() === $user->getId());

        return new ShareStatus(
            $mine->used ?? 0,
            $mine->share ?? 0,
            array_sum(array_map(static fn (AccountShare $account): int => $account->used, $accounts)),
            $this->limits()->monthlyTokens,
        );
    }

    /**
     * What is left of the common envelope this month and where the month's pace leads, with its dollar
     * equivalent.
     */
    public function forecast(): Forecast
    {
        $start = $this->monthStart();

        return new Forecast(
            $this->limits()->monthlyTokens,
            array_sum(array_map(static fn (AccountShare $account): int => $account->used, $this->accounts())),
            $start,
            $start->modify('first day of next month'),
            $this->clock->now(),
            $this->tokenPrice(),
        );
    }

    /**
     * Real price of a token, to show tokens in dollars too (an estimate): the average of the paid calls of the
     * last 30 days (console included); without any, the input price of the first OpenRouter connector's model; null when
     * neither is known (OpenRouter unreachable, variable price).
     */
    public function tokenPrice(): ?TokenPrice
    {
        $recent = $this->calls->totalSince($this->clock->now()->modify(self::PRICE_WINDOW));
        if ($recent['tokens'] > 0) {
            return new TokenPrice($this->billing->real($recent['cost']) / $recent['tokens'], TokenPrice::AVERAGE);
        }
        $connector = $this->catalog->names(ConnectorType::OpenRouter)[0] ?? null;
        $pricing = null === $connector ? null : $this->models->find($this->catalog->modelOf($connector))?->pricing;
        if (!$pricing instanceof OpenRouterPricing || $pricing->isVariable()) {
            return null;
        }

        return new TokenPrice($this->billing->real($pricing->promptPerMillion()) / 1_000_000, TokenPrice::MODEL);
    }

    /**
     * What the whole harness spent this month on paid calls, real price (console calls included).
     */
    public function harnessSpend(): float
    {
        return $this->billing->real($this->calls->totalSince($this->monthStart())['cost']);
    }

    /**
     * Why a new turn with this model would be refused at once, before it is queued; null: it may go.
     * The turn's own budget is not checked here: a new turn has used nothing yet.
     *
     * @return ?string TurnFailure::HARNESS_BUDGET or SHARE_SPENT
     */
    public function refusal(User $user, string $agent): ?string
    {
        try {
            $this->check($user, null, $agent);
        } catch (LimitReached $limit) {
            return $limit->kind;
        }

        return null;
    }

    /**
     * Throws when a paid call must not be made: the harness's dollars, then the account's share, then the turn's
     * budget. No account (console): the harness's dollars only.
     *
     * @throws LimitReached
     */
    public function check(?User $owner, ?string $turnId, ?string $agent = null): void
    {
        if (!$this->isPaid($agent)) {
            return;
        }
        $limits = $this->limits();
        if ($this->harnessSpend() >= $limits->monthlyDollars) {
            throw LimitReached::harness();
        }
        if (!$owner instanceof User) {
            return;
        }
        $status = $this->statusOf($owner);
        if (!$status instanceof ShareStatus || $status->spent()) {
            throw LimitReached::share();
        }
        if (null !== $turnId && $this->calls->tokensOfTurn($turnId) >= $limits->turnTokens) {
            throw LimitReached::turn();
        }
    }
}
