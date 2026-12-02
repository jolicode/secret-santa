<?php

/*
 * This file is part of the Secret Santa project.
 *
 * (c) JoliCode <coucou@jolicode.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace JoliCode\SecretSanta\Tests\Controller;

use JoliCode\SecretSanta\Model\ApplicationToken;
use JoliCode\SecretSanta\Model\Config;
use JoliCode\SecretSanta\Model\SecretSanta;
use JoliCode\SecretSanta\Model\User;
use Symfony\Component\HttpFoundation\RedirectResponse;

class SantaControllerTest extends BaseWebTestCase
{
    use SessionPrepareTrait;

    public function testRunPageRedirectsToAuthPage(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/run/slack');
        $response = $client->getResponse();

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/auth/slack', $response->getTargetUrl());
    }

    public function testFinishPageReturns404WithoutHash(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/finish');
        $response = $client->getResponse();

        self::assertSame(404, $response->getStatusCode());
    }

    public function testFinishPageWorksWithInvalidHash(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/finish/13456');
        $response = $client->getResponse();

        self::assertSame(404, $response->getStatusCode());
    }

    public function testFinishPageWorksWithValidHashForSuccessfulSecretSanta(): void
    {
        $config = new Config('my_application', 'toto', null);
        $config->setAvailableUsers(
            [
                'toto1' => new User('toto1', 'Toto 1'),
                'toto2' => new User('toto2', 'Toto 2'),
                'toto3' => new User('toto3', 'Toto 3'),
            ]
        );
        $config->setSelectedUsers(['toto1', 'toto2', 'toto3']);
        $config->setMessage('hello test');

        $secretSanta = new SecretSanta('azerty', [
            'toto1' => 'toto2',
            'toto2' => 'toto3',
        ], $config);
        $secretSanta->markAssociationAsProceeded('toto1');
        $secretSanta->markAssociationAsProceeded('toto2');

        $client = static::createClient();
        $this->prepareSession($client, 'secret-santa-azerty', $secretSanta);

        $crawler = $client->request('GET', '/finish/azerty');
        $response = $client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $crawler->filter('html:contains("Well done! All messages were sent")'));
    }

    public function testFinishPageWorksWithValidHashForFailedSecretSanta(): void
    {
        $config = new Config('my_application', 'toto', null);
        $config->setAvailableUsers(
            [
                'toto1' => new User('toto1', 'Toto 1'),
                'toto2' => new User('toto2', ''),
                'toto3' => new User('toto3', 'Toto 3'),
            ]
        );
        $config->setSelectedUsers(['toto1', 'toto2', 'toto3']);
        $config->setMessage('hello test');

        $secretSanta = new SecretSanta('azerty', [
            'toto1' => 'toto2',
            'toto2' => 'toto3',
            'toto3' => 'toto1',
        ], $config);
        $secretSanta->addError('Knock knock. Who\'s there? A santa error!', 'toto1');

        $client = static::createClient();
        $this->prepareSession($client, 'secret-santa-azerty', $secretSanta);

        $crawler = $client->request('GET', '/finish/azerty');
        $response = $client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(1, $crawler->filter('html:contains("All the messages are not sent yet, please read carefully")'));
        self::assertCount(1, $crawler->filter('html:contains("Knock knock. Who\'s there? A santa error!")'));
        self::assertCount(1, $crawler->filter('html:contains("Toto 1 must offer a gift to xxxxx")'));
        self::assertCount(1, $crawler->filter('html:contains("toto2 must offer a gift to xxxxx")'));
    }

    public function testFinishPageEscapesHtmlComingFromUserNames(): void
    {
        // A display name (and thus the error that quotes it) comes from the chat platform and can
        // carry HTML: the finish page must render it literally, not as markup.
        $errorPayload = '<img src=x onerror=alert(1)>';
        $receiverPayload = '<img src=x onerror=alert(2)>';

        $config = new Config('my_application', 'toto', null);
        $config->setAvailableUsers([
            'u1' => new User('u1', 'Alice'),
            'u2' => new User('u2', $receiverPayload),
        ]);
        $config->setSelectedUsers(['u1', 'u2']);

        $secretSanta = new SecretSanta('azerty', ['u1' => 'u2', 'u2' => 'u1'], $config);
        $secretSanta->addError(\sprintf('Fail to send message to @%s.', $errorPayload), 'u1');

        $client = static::createClient();
        $this->prepareSession($client, 'secret-santa-azerty', $secretSanta);

        $client->request('GET', '/finish/azerty');
        $content = (string) $client->getResponse()->getContent();

        self::assertSame(200, $client->getResponse()->getStatusCode());
        // Would reappear if the error was rendered with |raw or a name was printed unescaped
        self::assertStringNotContainsString('<img src=x onerror', $content);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $content);
    }

    public function testSpoilWorksWithValidCode(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/spoil');
        $response = $client->getResponse();

        self::assertSame(200, $response->getStatusCode());

        $form = $crawler->selectButton('Reveal the repartition')->form();
        $form['code']->setValue('v2@eyJUb3RvIDEiOiJUb3RvIDIiLCJUb3RvIDIiOiJUb3RvIDMiLCJUb3RvIDMiOiJUb3RvIDEifQ==');

        $crawler = $client->submit($form);
        $response = $client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Here is the secret repartition', $response->getContent());
        self::assertStringContainsString('<strong>Toto 1</strong> <span>must offer a gift to</span> <strong>Toto 2</strong>', $response->getContent());
        self::assertStringContainsString('<strong>Toto 2</strong> <span>must offer a gift to</span> <strong>Toto 3</strong>', $response->getContent());
        self::assertStringContainsString('<strong>Toto 3</strong> <span>must offer a gift to</span> <strong>Toto 1</strong>', $response->getContent());
    }

    public function testSpoilWorksWithInvalidCode(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/spoil');
        $response = $client->getResponse();

        self::assertSame(200, $response->getStatusCode());

        $form = $crawler->selectButton('Reveal the repartition')->form();
        $form['code']->setValue('v2@yolo');

        $crawler = $client->submit($form);
        $response = $client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('This code could not be decoded', $response->getContent());
    }

    public function testParticipantsIgnoresIdsThatWereNotLoaded(): void
    {
        $client = static::createClient();

        $config = new Config('slack', 'toto', null);
        $config->setAvailableUsers([
            'toto1' => new User('toto1', 'Toto 1', ['image' => '', 'nickname' => '', 'team' => null, 'restricted' => false]),
            'toto2' => new User('toto2', 'Toto 2', ['image' => '', 'nickname' => '', 'team' => null, 'restricted' => false]),
        ]);
        $config->setUsersLoaded(true);

        $this->prepareSession($client, [
            'santa.slack.token' => new ApplicationToken('token', ['team' => 'team']),
            'santa.slack.admin' => new User('toto1', 'Toto 1'),
            'config' => $config,
        ]);

        // One real participant and one forged id: after filtering only one remains, which is not enough
        $crawler = $client->request('POST', '/participants/slack', ['selectedUsers' => ['toto1', 'forged-id']]);

        self::assertSame(200, $client->getResponse()->getStatusCode(), 'The forged id is dropped, so the draw does not start.');
        self::assertStringContainsString('You have to select at least 2 users', $crawler->text());
    }

    public function testExclusionsRejectSelfExclusion(): void
    {
        $client = static::createClient();

        $config = new Config('slack', 'toto', null);
        $config->setAvailableUsers([
            'toto1' => new User('toto1', 'Toto 1', ['image' => '', 'nickname' => '', 'team' => null, 'restricted' => false]),
            'toto2' => new User('toto2', 'Toto 2', ['image' => '', 'nickname' => '', 'team' => null, 'restricted' => false]),
            'toto3' => new User('toto3', 'Toto 3', ['image' => '', 'nickname' => '', 'team' => null, 'restricted' => false]),
        ]);
        $config->setSelectedUsers(['toto1', 'toto2', 'toto3']);

        $this->prepareSession($client, [
            'santa.slack.token' => new ApplicationToken('token', ['team' => 'team']),
            'santa.slack.admin' => new User('toto1', 'Toto 1'),
            'config' => $config,
        ]);

        $crawler = $client->request('POST', '/exclusions/slack', ['exclusions' => ['exclusions' => ['toto1' => ['toto1']]]]);

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertStringContainsString('A user cannot exclude themselves.', $crawler->text());
    }

    public function testExclusionsAndNotesOfUnselectedUsersAreDropped(): void
    {
        $client = static::createClient();

        $config = new Config('slack', 'toto', null);
        $config->setAvailableUsers([
            'toto1' => new User('toto1', 'Toto 1', ['image' => '', 'nickname' => '', 'team' => null, 'restricted' => false]),
            'toto2' => new User('toto2', 'Toto 2', ['image' => '', 'nickname' => '', 'team' => null, 'restricted' => false]),
            'toto3' => new User('toto3', 'Toto 3', ['image' => '', 'nickname' => '', 'team' => null, 'restricted' => false]),
        ]);
        $config->setSelectedUsers(['toto1', 'toto2']);
        $config->setExclusions(['toto1' => ['toto2', 'toto3'], 'toto3' => ['toto1']]);
        $config->setNotes(['toto1' => 'Loves tea', 'toto3' => 'Not selected anymore']);

        $this->prepareSession($client, [
            'santa.slack.token' => new ApplicationToken('token', ['team' => 'team']),
            'santa.slack.admin' => new User('toto1', 'Toto 1'),
            'config' => $config,
        ]);

        $crawler = $client->request('GET', '/exclusions/slack');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame([['exclusions[exclusions][toto1][]', 'toto2']], $crawler->filter('.exclusion-item input')->extract(['name', 'value']));

        $crawler = $client->request('GET', '/message/slack');

        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame(['message[notes][toto1]', 'message[notes][toto2]'], $crawler->filter('textarea[name^="message[notes]"]')->extract(['name']));
        self::assertSame('Loves tea', $crawler->filter('textarea[name="message[notes][toto1]"]')->text());
    }
}
