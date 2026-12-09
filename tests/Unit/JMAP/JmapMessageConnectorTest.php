<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 * AI-NOTICE:Schema-Version=0.1
 * AI-NOTICE:License=AGPL-3.0-or-later
 * AI-NOTICE:Project=mail
 * AI-NOTICE:Repository=https://github.com/pi0n00r/mail
 * AI-NOTICE:Network-Service=AGPL §13 applies when this file is part of a network-exposed service
 */

namespace OCA\Mail\Tests\Unit\JMAP;

use ChristophWurst\Nextcloud\Testing\TestCase;
use Generator;
use JmapClient\Responses\Quota\QuotaParameters;
use OCA\Mail\Account;
use OCA\Mail\Db\Mailbox;
use OCA\Mail\Db\MailboxMapper;
use OCA\Mail\Db\Message;
use OCA\Mail\Db\MessageMapper;
use OCA\Mail\Exception\ServiceException;
use OCA\Mail\JMAP\JmapMessageAdapter;
use OCA\Mail\JMAP\JmapMessageConnector;
use OCA\Mail\Service\JMAP\JmapOperationsService;
use OCA\Mail\Service\Search\SearchQuery;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

final class JmapMessageConnectorTest extends TestCase {
	private JmapOperationsService&MockObject $jmapOperationsService;
	private MessageMapper&MockObject $dbMessageMapper;
	private MailboxMapper&MockObject $mailboxMapper;
	private JmapMessageConnector $connector;
	private Account&MockObject $account;
	private Mailbox $mailbox;

	protected function setUp(): void {
		parent::setUp();

		$this->jmapOperationsService = $this->createMock(JmapOperationsService::class);
		$this->dbMessageMapper = $this->createMock(MessageMapper::class);
		$this->mailboxMapper = $this->createMock(MailboxMapper::class);
		$this->account = $this->createMock(Account::class);
		$this->mailbox = new Mailbox();
		$this->mailbox->setId(7);
		$this->mailbox->setRemoteId('mailbox-1');
		$this->mailbox->setSelectable(true);

		$this->connector = new JmapMessageConnector(
			$this->jmapOperationsService,
			$this->createMock(JmapMessageAdapter::class),
			$this->dbMessageMapper,
			$this->mailboxMapper,
			$this->createMock(IEventDispatcher::class),
			$this->createMock(LoggerInterface::class),
		);
	}

	private static function quota(array $properties): QuotaParameters {
		return new QuotaParameters(array_merge([
			'id' => 'quota',
			'resourceType' => 'octets',
			'used' => 100,
			'hardLimit' => 1000,
			'scope' => 'account',
			'name' => 'Storage',
			'types' => ['Email'],
		], $properties));
	}

	public function testGetQuotaWithoutQuotas(): void {
		$this->jmapOperationsService->expects(self::once())
			->method('connect')
			->with($this->account)
			->willReturn(true);
		$this->jmapOperationsService->expects(self::once())
			->method('quotaFetch')
			->willReturn([]);

		$quota = $this->connector->getQuota($this->account);

		self::assertNull($quota);
	}

	public function testGetQuotaReturnsEmailStorageQuota(): void {
		$this->jmapOperationsService->method('quotaFetch')
			->willReturn([self::quota(['used' => 2048, 'hardLimit' => 4096])]);

		$quota = $this->connector->getQuota($this->account);

		self::assertNotNull($quota);
		self::assertSame(2048, $quota->getUsage());
		self::assertSame(4096, $quota->getLimit());
	}

	public function testGetQuotaIgnoresUnrelatedQuotas(): void {
		$this->jmapOperationsService->method('quotaFetch')
			->willReturn([
				self::quota(['resourceType' => 'count', 'used' => 999, 'hardLimit' => 1000]),
				self::quota(['types' => ['Calendar'], 'used' => 999, 'hardLimit' => 1000]),
				self::quota(['types' => null]),
				self::quota(['hardLimit' => 0]),
				self::quota(['hardLimit' => null]),
				self::quota(['used' => null]),
			]);

		$quota = $this->connector->getQuota($this->account);

		self::assertNull($quota);
	}

	public function testGetQuotaSelectsQuotaClosestToLimit(): void {
		$this->jmapOperationsService->method('quotaFetch')
			->willReturn([
				self::quota(['scope' => 'account', 'used' => 100, 'hardLimit' => 1000]),
				self::quota(['scope' => 'domain', 'used' => 900, 'hardLimit' => 1000]),
				self::quota(['scope' => 'global', 'used' => 5000, 'hardLimit' => 100000]),
			]);

		$quota = $this->connector->getQuota($this->account);

		self::assertNotNull($quota);
		self::assertSame(900, $quota->getUsage());
		self::assertSame(1000, $quota->getLimit());
	}

	public function testGetQuotaPropagatesServiceException(): void {
		$this->jmapOperationsService->method('quotaFetch')
			->willThrowException(new ServiceException('request failed'));

		$this->expectException(ServiceException::class);

		$this->connector->getQuota($this->account);
	}

	public function testSyncMailboxStoresEveryPage(): void {
		$local = $this->message('m3');
		$local->setUid(5);
		$this->jmapOperationsService->method('entityDelta')
			->with('mailbox-1', '')
			->willReturn(['state' => 'query-state', 'additions' => ['m1', 'm2', 'm3'], 'modifications' => [], 'deletions' => []]);
		$this->jmapOperationsService->method('entityFetchMessagePagesForMailbox')
			->with('mailbox-1', 'm1', 'm2', 'm3')
			->willReturn($this->pages(
				['m1' => $this->message('m1'), 'm2' => $this->message('m2')],
				['m3' => $this->message('m3')],
			));
		$this->dbMessageMapper->method('findHighestUid')->willReturn(10);
		$this->dbMessageMapper->method('findByRemoteIds')
			->willReturnCallback(fn (Mailbox $mailbox, array $ids): array => match ($ids) {
				['m1', 'm2'] => [],
				['m3'] => [$local],
			});
		$inserted = [];
		$this->dbMessageMapper->expects(self::once())
			->method('insertBulk')
			->willReturnCallback(function (Account $account, Message ...$messages) use (&$inserted): void {
				$inserted = $messages;
			});
		$this->dbMessageMapper->expects(self::once())
			->method('updateBulk')
			->with($this->account, true, $local)
			->willReturn([]);
		$this->mailboxMapper->expects(self::once())->method('update')->with($this->mailbox);

		$result = $this->connector->syncMailbox($this->account, $this->mailbox, $this->createMock(LoggerInterface::class), 0);

		$this->assertSame([11, 12], $result->new);
		$this->assertSame([5], $result->modified);
		$this->assertSame('query-state', $result->state);
		$this->assertSame([11, 12], array_map(static fn (Message $message): int => $message->getUid(), $inserted));
		$this->assertSame(7, $inserted[0]->getMailboxId());
	}

	public function testSyncMailboxStoresEachPageBeforeFetchingTheNext(): void {
		$events = [];
		$this->jmapOperationsService->method('entityDelta')
			->willReturn(['state' => 'query-state', 'additions' => ['m1', 'm2'], 'modifications' => [], 'deletions' => []]);
		$this->jmapOperationsService->method('entityFetchMessagePagesForMailbox')
			->willReturnCallback(function () use (&$events): Generator {
				$events[] = 'fetch m1';
				yield ['m1' => $this->message('m1')];
				$events[] = 'fetch m2';
				yield ['m2' => $this->message('m2')];
			});
		$this->dbMessageMapper->method('findByRemoteIds')->willReturn([]);
		$this->dbMessageMapper->expects(self::exactly(2))
			->method('insertBulk')
			->willReturnCallback(function (Account $account, Message ...$messages) use (&$events): void {
				$events[] = 'insert ' . $messages[0]->getRemoteId();
			});

		$this->connector->syncMailbox($this->account, $this->mailbox, $this->createMock(LoggerInterface::class), 0);

		$this->assertSame(['fetch m1', 'insert m1', 'fetch m2', 'insert m2'], $events);
	}

	public function testSyncMailboxWithoutChangesFetchesNothing(): void {
		$this->mailbox->setState('query-state');
		$this->jmapOperationsService->method('entityDelta')
			->willReturn(['state' => 'query-state', 'additions' => [], 'modifications' => [], 'deletions' => []]);
		$this->jmapOperationsService->expects(self::never())->method('entityFetchMessagePagesForMailbox');
		$this->mailboxMapper->expects(self::never())->method('update');

		$result = $this->connector->syncMailbox($this->account, $this->mailbox, $this->createMock(LoggerInterface::class), 0);

		$this->assertSame('query-state', $result->state);
	}

	public function testSyncMailboxWithOnlyDeletionsFetchesNothingAndSavesState(): void {
		$this->mailbox->setState('query-state');
		$deleted = $this->message('m1');
		$deleted->setUid(3);
		$this->jmapOperationsService->method('entityDelta')
			->willReturn(['state' => 'query-state-2', 'additions' => [], 'modifications' => [], 'deletions' => ['m1']]);
		$this->jmapOperationsService->expects(self::never())->method('entityFetchMessagePagesForMailbox');
		$this->dbMessageMapper->method('findByRemoteIds')->with($this->mailbox, ['m1'])->willReturn([$deleted]);
		$this->dbMessageMapper->expects(self::once())->method('deleteByRemoteIds')->with($this->mailbox, 'm1');
		$this->dbMessageMapper->expects(self::never())->method('insertBulk');
		$this->dbMessageMapper->expects(self::never())->method('updateBulk');
		$this->mailboxMapper->expects(self::once())->method('update')->with($this->mailbox);

		$result = $this->connector->syncMailbox($this->account, $this->mailbox, $this->createMock(LoggerInterface::class), 0);

		$this->assertSame([3], $result->deleted);
		$this->assertSame('query-state-2', $result->state);
	}

	public function testSyncMailboxKeepsStoredPagesButNotStateWhenALaterPageFails(): void {
		$this->jmapOperationsService->method('entityDelta')
			->willReturn(['state' => 'query-state', 'additions' => ['m1', 'm2'], 'modifications' => [], 'deletions' => []]);
		$this->jmapOperationsService->method('entityFetchMessagePagesForMailbox')
			->willReturnCallback(function (): Generator {
				yield ['m1' => $this->message('m1')];
				throw new ServiceException('JMAP request failed: timeout');
			});
		$this->dbMessageMapper->method('findByRemoteIds')->willReturn([]);
		$this->dbMessageMapper->expects(self::once())->method('insertBulk');
		$this->mailboxMapper->expects(self::never())->method('update');

		$this->expectException(ServiceException::class);

		try {
			$this->connector->syncMailbox($this->account, $this->mailbox, $this->createMock(LoggerInterface::class), 0);
		} finally {
			$this->assertNull($this->mailbox->getState());
		}
	}

	public function testFullSnapshotReconcilesWithoutChangingExistingUids(): void {
		$this->mailbox->setState('query-state');
		$stale = $this->message('m1');
		$stale->setUid(2);
		$existing = $this->message('m2');
		$existing->setUid(5);
		$existing->setMessageId('<preserved@example.com>');
		$this->jmapOperationsService->method('entityDelta')->willReturn([
			'state' => 'email-v1:state-1',
			'complete' => true,
			'additions' => ['m2', 'm3'],
			'modifications' => [],
			'deletions' => [],
		]);
		$this->dbMessageMapper->method('findAllRemoteIds')->with($this->mailbox)->willReturn(['m1', 'm2']);
		$this->jmapOperationsService->method('entityFetchMessagePagesForMailbox')
			->with('mailbox-1', 'm2', 'm3')
			->willReturn($this->pages(['m2' => $this->message('m2'), 'm3' => $this->message('m3')]));
		$this->dbMessageMapper->method('findHighestUid')->willReturn(10);
		$this->dbMessageMapper->method('findByRemoteIds')
			->willReturnCallback(static fn (Mailbox $mailbox, array $ids): array => match ($ids) {
				['m2', 'm3'] => [$existing],
				['m1'] => [$stale],
				default => [],
			});
		$this->dbMessageMapper->expects(self::once())->method('insertBulk')
			->with($this->account, self::callback(static fn (Message $message): bool => $message->getRemoteId() === 'm3' && $message->getUid() === 11 && $message->getMessageId() !== null));
		$this->dbMessageMapper->expects(self::once())->method('updateBulk')->with($this->account, true, $existing);
		$this->dbMessageMapper->expects(self::once())->method('deleteByRemoteIds')->with($this->mailbox, 'm1');

		$result = $this->connector->syncMailbox($this->account, $this->mailbox, $this->createMock(LoggerInterface::class), 0);

		$this->assertSame([11], $result->new);
		$this->assertSame([5], $result->modified);
		$this->assertSame([2], $result->deleted);
		$this->assertSame('<preserved@example.com>', $existing->getMessageId());
		$this->assertSame('email-v1:state-1', $result->state);
	}

	public function testFlagOnlyChangeUpdatesCachedMessage(): void {
		$this->mailbox->setState('email-v1:old');
		$existing = $this->message('m1');
		$existing->setUid(7);
		$existing->setFlagSeen(true);
		$remote = $this->message('m1');
		$remote->setFlagSeen(false);
		$this->jmapOperationsService->method('entityDelta')->willReturn([
			'state' => 'email-v1:new',
			'complete' => false,
			'additions' => [],
			'modifications' => ['m1'],
			'deletions' => [],
		]);
		$this->jmapOperationsService->method('entityFetchMessagePagesForMailbox')
			->willReturn($this->pages(['m1' => $remote]));
		$this->dbMessageMapper->method('findByRemoteIds')->willReturn([$existing]);
		$this->dbMessageMapper->expects(self::once())->method('updateBulk')
			->with($this->account, true, self::callback(static fn (Message $message): bool => $message->getUid() === 7 && !$message->getFlagSeen()));
		$this->dbMessageMapper->expects(self::never())->method('insertBulk');
		$this->dbMessageMapper->expects(self::never())->method('deleteByRemoteIds');

		$result = $this->connector->syncMailbox($this->account, $this->mailbox, $this->createMock(LoggerInterface::class), 0);

		$this->assertSame([7], $result->modified);
		$this->assertSame('email-v1:new', $result->state);
	}

	public function testChangedMessageMovedOutRemovesCachedMembership(): void {
		$this->mailbox->setState('email-v1:old');
		$existing = $this->message('m1');
		$existing->setUid(7);
		$this->jmapOperationsService->method('entityDelta')->willReturn([
			'state' => 'email-v1:new',
			'complete' => false,
			'additions' => [],
			'modifications' => ['m1'],
			'deletions' => [],
		]);
		$this->jmapOperationsService->method('entityFetchMessagePagesForMailbox')
			->willReturn($this->pages([]));
		$this->dbMessageMapper->method('findByRemoteIds')->with($this->mailbox, ['m1'])->willReturn([$existing]);
		$this->dbMessageMapper->expects(self::once())->method('deleteByRemoteIds')->with($this->mailbox, 'm1');
		$this->dbMessageMapper->expects(self::never())->method('updateBulk');

		$result = $this->connector->syncMailbox($this->account, $this->mailbox, $this->createMock(LoggerInterface::class), 0);

		$this->assertSame([7], $result->deleted);
		$this->assertSame('email-v1:new', $result->state);
	}

	public function testFindMessagesSearchesEveryIdentifier(): void {
		$found = $this->message('m2');
		$found->setUid(12);
		$this->jmapOperationsService->expects(self::once())
			->method('entityIdentifiers')
			->with('mailbox-1', [])
			->willReturn(['state' => 'query-state', 'list' => ['m1', 'm2']]);
		$this->dbMessageMapper->expects(self::once())
			->method('findByRemoteIds')
			->with($this->mailbox, ['m1', 'm2'])
			->willReturn([$found]);

		$uids = $this->connector->findMessages($this->account, $this->mailbox, new SearchQuery());

		$this->assertSame([12], $uids);
	}

	public function testFindMessagesWithoutMatchesReturnsNothing(): void {
		$this->jmapOperationsService->method('entityIdentifiers')
			->willReturn(['state' => 'query-state', 'list' => []]);
		$this->dbMessageMapper->method('findByRemoteIds')->with($this->mailbox, [])->willReturn([]);

		$this->assertSame([], $this->connector->findMessages($this->account, $this->mailbox, new SearchQuery()));
	}

	private function message(string $remoteId): Message {
		$message = new Message();
		$message->setRemoteId($remoteId);
		return $message;
	}

	/**
	 * @param array<string, Message> ...$pages
	 */
	private function pages(array ...$pages): Generator {
		foreach ($pages as $page) {
			yield $page;
		}
	}
}
