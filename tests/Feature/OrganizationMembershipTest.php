<?php

declare(strict_types=1);

namespace Inventoros\Plugins\WebhooksPlus\Tests\Feature;

use App\Models\Notification;
use App\Models\User;
use Inventoros\Plugins\WebhooksPlus\Delivery\EndpointState;
use Inventoros\Plugins\WebhooksPlus\Tests\TestCase;

/**
 * Members who work in the organization through a membership (their home
 * organization is another one) are told when an endpoint is paused
 * automatically, like the organization's own managers, with the permission
 * they hold in this organization. Users of other organizations without a
 * membership are not.
 */
final class OrganizationMembershipTest extends TestCase
{
    private const MEMBERSHIPS = 'App\\Services\\Organizations\\OrganizationMembershipService';

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(self::MEMBERSHIPS)) {
            $this->markTestSkipped('This core has no organization memberships.');
        }
    }

    private function memberFromElsewhere(string $homeRole, string $roleHere): User
    {
        $user = $this->makeUser($this->makeOrganization('Elsewhere'), $homeRole);
        app(self::MEMBERSHIPS)->add($this->organization->refresh(), $user, $roleHere);

        return $user;
    }

    /**
     * @return array<int, int>
     */
    private function notifiedAfterAutoDisable(): array
    {
        $webhook = $this->makeWebhook();

        $this->assertTrue(app(EndpointState::class)->autoDisable($webhook, 5, 'HTTP 503'));

        return Notification::query()->withoutGlobalScopes()
            ->where('type', 'webhooks_plus_endpoint_disabled')
            ->where('organization_id', $this->organization->id)
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function test_a_manager_from_another_organization_is_told_when_an_endpoint_is_paused(): void
    {
        $member = $this->memberFromElsewhere('member', 'admin');

        $notified = $this->notifiedAfterAutoDisable();

        $this->assertContains($member->id, $notified);
        $this->assertContains($this->admin->id, $notified);
    }

    public function test_the_permission_held_in_this_organization_decides(): void
    {
        // An administrator at home, a plain member here.
        $member = $this->memberFromElsewhere('admin', 'member');

        $notified = $this->notifiedAfterAutoDisable();

        $this->assertNotContains($member->id, $notified);
        $this->assertContains($this->admin->id, $notified);
    }

    public function test_users_of_other_organizations_are_not_told(): void
    {
        $outsider = $this->makeUser($this->makeOrganization('Elsewhere'), 'admin');

        $notified = $this->notifiedAfterAutoDisable();

        $this->assertNotContains($outsider->id, $notified);
        $this->assertSame([(int) $this->admin->id], $notified);
    }
}
