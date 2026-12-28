<?php

namespace Elcreator\aPaywall\Mcp;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Admin\AdminFailure;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aPaywall\Access\MembershipRepository;
use Elcreator\aPaywall\Integration\Afina\EntitlementSubscriber;
use Elcreator\aPaywall\Levels\InvalidLevelConfig;
use Elcreator\aPaywall\Levels\Levels;
use Elcreator\aPaywall\Paywall;
use Elcreator\aPaywall\Credits\Credits;
use Elcreator\aPaywall\Subscriptions\LevelGrants;
use Elcreator\aPaywall\Subscriptions\LevelMap;
use Elcreator\aPaywall\Support\Times;
use Elcreator\aPaywall\aPaywallServiceProvider;
use Illuminate\Contracts\Container\Container;

/**
 * The reads behind aPaywall's MCP tools, for the manager the call acts as. Every method checks the
 * permission itself. Personal data stays minimal (LB-EU-GDPR-MINIMISATION): a user is named by id,
 * the e-mail only masked.
 */
final class Operations
{
    public function __construct(private readonly Container $app, private readonly Access $access)
    {
    }

    public static function revision(): string
    {
        return 'apaywall-' . aPaywallServiceProvider::version();
    }

    /** `j***@e***.com`: the first letter of the local part and of the domain, and the top-level domain. */
    public static function maskEmail(string $email): string
    {
        $email = trim($email);
        $at = strrpos($email, '@');

        if ($email === '' || $at === false || $at === 0) {
            return $email === '' ? '' : '***';
        }

        $domain = substr($email, $at + 1);
        $dot = strrpos($domain, '.');
        $host = $dot === false ? $domain : substr($domain, 0, $dot);
        $tld = $dot === false ? '' : substr($domain, $dot);

        return mb_substr($email, 0, 1) . '***@' . ($host === '' ? '' : mb_substr($host, 0, 1)) . '***' . $tld;
    }

    /**
     * @param array<string, mixed> $a `user`: web user id
     * @return array<string, mixed>
     * @throws AdminFailure
     */
    public function level(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $user = $a['user'] ?? null;

        if (!(is_int($user) || (is_string($user) && ctype_digit($user))) || (int) $user <= 0) {
            throw AdminFailure::invalid('user', 'user is the web user id, a positive integer.');
        }

        $user = (int) $user;
        $db = $this->app->make('db')->connection();

        if (!$db->table('users')->where('id', $user)->exists()) {
            throw AdminFailure::notFound('No web user ' . $user . '.');
        }

        $levels = $this->levels();
        $paywall = $this->app->make(Paywall::class);
        $paywall->forget();
        $level = $paywall->levelOf($user);
        $grants = $this->app->make(LevelGrants::class);
        $credits = $this->app->make(Credits::class);
        $levelGroups = array_flip($levels->groupNames());

        return [
            'user' => [
                'id' => $user,
                'email' => self::maskEmail((string) $db->table('user_attributes')->where('internalKey', $user)->value('email')),
            ],
            'level' => ['code' => $level->code, 'label' => $level->label],
            'level_groups' => array_values(array_filter($this->app->make(MembershipRepository::class)->groupNames($user), static fn (string $g): bool => isset($levelGroups[$g]))),
            'added_groups' => $grants->addedGroups($user),
            'past_due' => $grants->pastDue($user) !== null,
            'credits' => ['balance' => $credits->balance($user), 'revocations' => $credits->revocations($user)],
            'sources' => array_map(static fn (array $row): array => [
                'source' => (string) $row['source'],
                'ref' => (string) $row['ref'],
                'level' => $row['level'] === null ? null : (string) $row['level'],
                'revision' => (int) $row['revision'],
                'past_due' => (bool) $row['past_due'],
                'access_until' => Times::utc(null, $row['access_until'], 'UTC'),
                'reason' => (string) $row['reason'],
                'note' => (string) $row['note'],
                'actor' => (string) $row['actor'],
                'plan_code' => (string) $row['plan_code'],
                'changed_at' => Times::utc(null, $row['changed_at'], 'UTC'),
                'updated_at' => Times::latest($row['updated_ts'], $row['updated_at'], $row['day_zone']),
            ], $grants->sources($user)),
        ];
    }

    /**
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     * @throws AdminFailure
     */
    public function health(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $db = $this->app->make('db')->connection();
        $schema = $db->getSchemaBuilder();
        $settings = (array) $this->app['config']->get('cms.settings.' . aPaywallServiceProvider::NAME, []);
        $tables = [];

        foreach ([LevelGrants::SOURCES, LevelGrants::GROUPS, 'paywall_access_revisions', 'paywall_entitlements', 'paywall_locks'] as $table) {
            $tables[$table] = $schema->hasTable($table);
        }

        $result = ['version' => aPaywallServiceProvider::version(), 'tables' => $tables, 'problems' => [], 'levels' => [], 'sources' => [], 'consumers' => $this->consumers()];

        try {
            $levels = $this->levels();
        } catch (InvalidLevelConfig $e) {
            $result['problems'] = $e->problems;

            return $result;
        }

        $groups = $this->app->make(MembershipRepository::class)->allGroupNames();
        $result['problems'] = array_merge($levels->missingGroups($groups), LevelMap::problems((array) ($settings['subscriptions'] ?? []), $levels));

        foreach ($levels->all() as $level) {
            $result['levels'][] = [
                'code' => $level->code,
                'label' => $level->label,
                'rank' => $level->rank,
                'groups' => $level->groups,
                'members' => $level->groups === [] ? null : (int) $db->table('member_groups')
                    ->join('membergroup_names', 'membergroup_names.id', '=', 'member_groups.user_group')
                    ->whereIn('membergroup_names.name', $level->groups)->distinct()->count('member_groups.member'),
            ];
        }

        if ($tables[LevelGrants::SOURCES]) {
            $rows = $db->table(LevelGrants::SOURCES)->whereNotNull('level')
                ->selectRaw('source, ref, COUNT(*) AS members, SUM(CASE WHEN past_due THEN 1 ELSE 0 END) AS past_due')
                ->groupBy('source', 'ref')->orderBy('source')->orderBy('ref')->get();

            foreach ($rows as $row) {
                $result['sources'][] = ['source' => (string) $row->source, 'ref' => (string) $row->ref, 'members' => (int) $row->members, 'past_due' => (int) $row->past_due];
            }
        }

        return $result;
    }

    /** @return list<string> aPaywall's membership consumers this process handles; empty without aFina */
    private function consumers(): array
    {
        $registry = 'Elcreator\aFina\Events\SubscriptionRegistry';

        if (!class_exists($registry) || !$this->app->bound($registry)) {
            return [];
        }

        return array_values(array_filter($this->app->make($registry)->handledConsumers(),
            static fn (string $id): bool => str_starts_with($id, EntitlementSubscriber::SOURCE . '/') && str_ends_with($id, '/membership.v1')));
    }

    private function levels(): Levels
    {
        return $this->app->make(Levels::class);
    }
}
