<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Tracing\Doctrine\DBAL;

use Doctrine\DBAL\Driver\Connection as DriverConnectionInterface;
use Doctrine\DBAL\Driver\Result as DriverResultInterface;
use Doctrine\DBAL\Driver\Statement as DriverStatementInterface;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\MockObject\MockObject;
use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\Tests\DoctrineTestCase;
use Sentry\SentryBundle\Tests\Tracing\Doctrine\DBAL\Fixture\NativeDriverConnectionInterfaceStub;
use Sentry\SentryBundle\Tracing\Doctrine\DBAL\TracingDriverConnectionForV2V3 as TracingDriverConnection;
use Sentry\SentryBundle\Tracing\Doctrine\DBAL\TracingDriverConnectionInterface;
use Sentry\SentryBundle\Tracing\Doctrine\DBAL\TracingStatement;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;

/**
 * @phpstan-import-type Params from \Doctrine\DBAL\DriverManager as ConnectionParams
 */
final class TracingDriverConnectionForV2V3Test extends DoctrineTestCase
{
    /**
     * @var MockObject&Sentry
     */
    private $sentry;

    /**
     * @var MockObject&DriverConnectionInterface
     */
    private $decoratedConnection;

    /**
     * @var TracingDriverConnection
     */
    private $connection;

    public static function setUpBeforeClass(): void
    {
        if (
            !self::isDoctrineDBALVersion2Installed()
            || !self::isDoctrineDBALVersion3Installed()
        ) {
            self::markTestSkipped();
        }
    }

    protected function setUp(): void
    {
        $this->sentry = $this->createMock(Sentry::class);
        $this->decoratedConnection = $this->createMock(DriverConnectionInterface::class);
        $this->connection = new TracingDriverConnection($this->sentry, $this->decoratedConnection, 'foo_platform', []);
    }

    /**
     * @dataProvider spanDataDataProvider
     *
     * @param array<string, mixed>  $params
     * @param array<string, string> $expectedData
     *
     * @phpstan-param ConnectionParams $params
     */
    public function testPrepare(array $params, array $expectedData): void
    {
        $sql = 'SELECT 1 + 1';
        $statement = $this->createMock(DriverStatementInterface::class);
        $resultStatement = new TracingStatement($this->sentry, $statement, $sql, $expectedData);
        $connection = new TracingDriverConnection($this->sentry, $this->decoratedConnection, 'foo_platform', $params);

        $transaction = new Transaction(new TransactionContext());
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);

        $this->decoratedConnection->expects($this->once())
            ->method('prepare')
            ->with($sql)
            ->willReturn($statement);

        $this->assertEquals($resultStatement, $connection->prepare($sql));
        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame(TracingDriverConnection::SPAN_OP_CONN_PREPARE, $spans[1]->getOp());
        $this->assertSame($sql, $spans[1]->getDescription());
        $this->assertSame($expectedData, $spans[1]->getData());
        $this->assertNotNull($spans[1]->getEndTimestamp());
    }

    public function testPrepareDoesNothingIfNoSpanIsSetOnScope(): void
    {
        $sql = 'SELECT 1 + 1';
        $statement = $this->createMock(DriverStatementInterface::class);
        $resultStatement = new TracingStatement($this->sentry, $statement, $sql, ['db.system' => 'foo_platform']);

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn(null);

        $this->decoratedConnection->expects($this->once())
            ->method('prepare')
            ->with($sql)
            ->willReturn($statement);

        $this->assertEquals($resultStatement, $this->connection->prepare($sql));
    }

    public function testPrepareCanIgnorePrepareSpans(): void
    {
        $sql = 'SELECT 1 + 1';
        $statement = $this->createMock(DriverStatementInterface::class);
        $resultStatement = new TracingStatement($this->sentry, $statement, $sql, ['db.system' => 'foo_platform']);
        $connection = new TracingDriverConnection($this->sentry, $this->decoratedConnection, 'foo_platform', [], true);

        $this->sentry->expects($this->never())
            ->method('getSpan');

        $this->decoratedConnection->expects($this->once())
            ->method('prepare')
            ->with($sql)
            ->willReturn($statement);

        $this->assertEquals($resultStatement, $connection->prepare($sql));
    }

    /**
     * @dataProvider spanDataDataProvider
     *
     * @param array<string, mixed>  $params
     * @param array<string, string> $expectedData
     *
     * @phpstan-param ConnectionParams $params
     */
    public function testQuery(array $params, array $expectedData): void
    {
        $result = $this->createMock(DriverResultInterface::class);
        $connection = new TracingDriverConnection($this->sentry, $this->decoratedConnection, 'foo_platform', $params);
        $sql = 'SELECT 1 + 1';

        $transaction = new Transaction(new TransactionContext());
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);

        $this->decoratedConnection->expects($this->once())
            ->method('query')
            ->with($sql)
            ->willReturn($result);

        $this->assertSame($result, $connection->query($sql));
        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame(TracingDriverConnection::SPAN_OP_CONN_QUERY, $spans[1]->getOp());
        $this->assertSame($sql, $spans[1]->getDescription());
        $this->assertSame($expectedData, $spans[1]->getData());
        $this->assertNotNull($spans[1]->getEndTimestamp());
    }

    public function testQueryDoesNothingIfNoSpanIsSetOnScope(): void
    {
        $result = $this->createMock(DriverResultInterface::class);
        $sql = 'SELECT 1 + 1';

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn(null);

        $this->decoratedConnection->expects($this->once())
            ->method('query')
            ->with($sql)
            ->willReturn($result);

        $this->assertSame($result, $this->connection->query($sql));
    }

    public function testQueryDoesNotCreateSpanIfParentSpanIsNotSampled(): void
    {
        $result = $this->createMock(DriverResultInterface::class);
        $sql = 'SELECT 1 + 1';

        $transactionContext = new TransactionContext();
        $transactionContext->setSampled(false);

        $transaction = new Transaction($transactionContext);
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);

        $this->decoratedConnection->expects($this->once())
            ->method('query')
            ->with($sql)
            ->willReturn($result);

        $this->assertSame($result, $this->connection->query($sql));
        $this->assertNotNull($transaction->getSpanRecorder());
        $this->assertCount(1, $transaction->getSpanRecorder()->getSpans());
    }

    public function testQuote(): void
    {
        $this->decoratedConnection->expects($this->once())
            ->method('quote')
            ->with('foo', ParameterType::STRING)
            ->willReturn('foo');

        $this->assertSame('foo', $this->connection->quote('foo'));
    }

    /**
     * @dataProvider spanDataDataProvider
     *
     * @param array<string, mixed>  $params
     * @param array<string, string> $expectedData
     *
     * @phpstan-param ConnectionParams $params
     */
    public function testExec(array $params, array $expectedData): void
    {
        $connection = new TracingDriverConnection($this->sentry, $this->decoratedConnection, 'foo_platform', $params);
        $sql = 'SELECT 1 + 1';

        $transaction = new Transaction(new TransactionContext());
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);

        $this->decoratedConnection->expects($this->once())
            ->method('exec')
            ->with($sql)
            ->willReturn(10);

        $this->assertSame(10, $connection->exec($sql));
        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame(TracingDriverConnection::SPAN_OP_CONN_EXEC, $spans[1]->getOp());
        $this->assertSame($sql, $spans[1]->getDescription());
        $this->assertSame($expectedData, $spans[1]->getData());
        $this->assertNotNull($spans[1]->getEndTimestamp());
    }

    public function testLastInsertId(): void
    {
        $this->decoratedConnection->expects($this->once())
            ->method('lastInsertId')
            ->with('foo')
            ->willReturn('10');

        $this->assertSame('10', $this->connection->lastInsertId('foo'));
    }

    /**
     * @dataProvider spanDataDataProvider
     *
     * @param array<string, mixed>  $params
     * @param array<string, string> $expectedData
     *
     * @phpstan-param ConnectionParams $params
     */
    public function testBeginTransaction(array $params, array $expectedData): void
    {
        $connection = new TracingDriverConnection($this->sentry, $this->decoratedConnection, 'foo_platform', $params);
        $transaction = new Transaction(new TransactionContext());
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);

        $this->decoratedConnection->expects($this->once())
            ->method('beginTransaction');

        $this->assertFalse($connection->beginTransaction());
        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame(TracingDriverConnection::SPAN_OP_CONN_BEGIN_TRANSACTION, $spans[1]->getOp());
        $this->assertSame('BEGIN TRANSACTION', $spans[1]->getDescription());
        $this->assertSame($expectedData, $spans[1]->getData());
        $this->assertNotNull($spans[1]->getEndTimestamp());
    }

    public function testBeginTransactionDoesNothingIfNoSpanIsSetOnScope(): void
    {
        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn(null);

        $this->decoratedConnection->expects($this->once())
            ->method('beginTransaction');

        $this->assertFalse($this->connection->beginTransaction());
    }

    /**
     * @dataProvider spanDataDataProvider
     *
     * @param array<string, mixed>  $params
     * @param array<string, string> $expectedData
     *
     * @phpstan-param ConnectionParams $params
     */
    public function testCommit(array $params, array $expectedData): void
    {
        $connection = new TracingDriverConnection($this->sentry, $this->decoratedConnection, 'foo_platform', $params);
        $transaction = new Transaction(new TransactionContext());
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);

        $this->decoratedConnection->expects($this->once())
            ->method('commit');

        $this->assertFalse($connection->commit());
        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame(TracingDriverConnection::SPAN_OP_TRANSACTION_COMMIT, $spans[1]->getOp());
        $this->assertSame('COMMIT', $spans[1]->getDescription());
        $this->assertSame($expectedData, $spans[1]->getData());
        $this->assertNotNull($spans[1]->getEndTimestamp());
    }

    public function testCommitDoesNothingIfNoSpanIsSetOnScope(): void
    {
        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn(null);

        $this->decoratedConnection->expects($this->once())
            ->method('commit');

        $this->assertFalse($this->connection->commit());
    }

    /**
     * @dataProvider spanDataDataProvider
     *
     * @param array<string, mixed>  $params
     * @param array<string, string> $expectedData
     *
     * @phpstan-param ConnectionParams $params
     */
    public function testRollBack(array $params, array $expectedData): void
    {
        $connection = new TracingDriverConnection($this->sentry, $this->decoratedConnection, 'foo_platform', $params);
        $transaction = new Transaction(new TransactionContext());
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);

        $this->decoratedConnection->expects($this->once())
            ->method('rollBack');

        $this->assertFalse($connection->rollBack());
        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame(TracingDriverConnection::SPAN_OP_TRANSACTION_ROLLBACK, $spans[1]->getOp());
        $this->assertSame('ROLLBACK', $spans[1]->getDescription());
        $this->assertSame($expectedData, $spans[1]->getData());
        $this->assertNotNull($spans[1]->getEndTimestamp());
    }

    public function testRollBackDoesNothingIfNoSpanIsSetOnScope(): void
    {
        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn(null);

        $this->decoratedConnection->expects($this->once())
            ->method('rollBack');

        $this->assertFalse($this->connection->rollBack());
    }

    public function testErrorCode(): void
    {
        if (!self::isDoctrineDBALVersion2Installed()) {
            self::markTestSkipped('This test requires the version of the "doctrine/dbal" Composer package to be ^2.13.');
        }

        $this->decoratedConnection->expects($this->once())
            ->method('errorCode')
            ->willReturn('1002');

        $this->assertSame('1002', $this->connection->errorCode());
    }

    public function testErrorCodeThrowsExceptionIfDecoratedConnectionDoesNotImplementMethod(): void
    {
        if (!self::isDoctrineDBALVersion3Installed()) {
            self::markTestSkipped('This test requires the version of the "doctrine/dbal" Composer package to be >= 3.3.');
        }

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('The Sentry\\SentryBundle\\Tracing\\Doctrine\\DBAL\\TracingDriverConnection::errorCode() method is not supported on Doctrine DBAL 3.0.');

        $this->connection->errorCode();
    }

    public function testErrorInfo(): void
    {
        if (!self::isDoctrineDBALVersion2Installed()) {
            self::markTestSkipped('This test requires the version of the "doctrine/dbal" Composer package to be ^2.13.');
        }

        $this->decoratedConnection->expects($this->once())
            ->method('errorInfo')
            ->willReturn(['foobar']);

        $this->assertSame(['foobar'], $this->connection->errorInfo());
    }

    public function testErrorInfoThrowsExceptionIfDecoratedConnectionDoesNotImplementMethod(): void
    {
        if (!self::isDoctrineDBALVersion3Installed()) {
            self::markTestSkipped('This test requires the version of the "doctrine/dbal" Composer package to be >= 3.3.');
        }

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('The Sentry\\SentryBundle\\Tracing\\Doctrine\\DBAL\\TracingDriverConnection::errorInfo() method is not supported on Doctrine DBAL 3.0.');

        $this->connection->errorInfo();
    }

    public function testGetWrappedConnection(): void
    {
        $connection = new TracingDriverConnection($this->sentry, $this->decoratedConnection, 'foo_platform', []);

        $this->assertSame($this->decoratedConnection, $connection->getWrappedConnection());
    }

    public function testGetNativeConnection(): void
    {
        $nativeConnection = new class {
        };

        $decoratedConnection = $this->createMock(NativeDriverConnectionInterfaceStub::class);
        $decoratedConnection->expects($this->once())
            ->method('getNativeConnection')
            ->willReturn($nativeConnection);

        $connection = new TracingDriverConnection($this->sentry, $decoratedConnection, 'foo_platform', []);

        $this->assertSame($nativeConnection, $connection->getNativeConnection());
    }

    public function testGetNativeConnectionThrowsExceptionIfDecoratedConnectionDoesNotImplementMethod(): void
    {
        $decoratedConnection = $this->createMock(TracingDriverConnectionInterface::class);
        $connection = new TracingDriverConnection($this->sentry, $decoratedConnection, 'foo_platform', []);

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessageMatches('/The connection ".*?" does not support accessing the native connection\./');

        $connection->getNativeConnection();
    }

    /**
     * @return \Generator<mixed>
     */
    public static function spanDataDataProvider(): \Generator
    {
        yield [
            [],
            ['db.system' => 'foo_platform'],
        ];

        yield [
            [
                'user' => 'root',
                'dbname' => 'INFORMATION_SCHEMA',
                'port' => 3306,
                'unix_socket' => '/var/run/mysqld/mysqld.sock',
            ],
            [
                'db.system' => 'foo_platform',
                'db.user' => 'root',
                'db.name' => 'INFORMATION_SCHEMA',
                'server.port' => '3306',
                'server.socket.address' => 'Unix',
            ],
        ];

        yield [
            [
                'user' => 'root',
                'dbname' => 'INFORMATION_SCHEMA',
                'port' => 3306,
                'memory' => true,
            ],
            [
                'db.system' => 'foo_platform',
                'db.user' => 'root',
                'db.name' => 'INFORMATION_SCHEMA',
                'server.port' => '3306',
                'server.socket.address' => 'inproc',
            ],
        ];

        yield [
            [
                'host' => 'localhost',
            ],
            [
                'db.system' => 'foo_platform',
                'server.address' => 'localhost',
            ],
        ];

        yield [
            [
                'host' => '127.0.0.1',
            ],
            [
                'db.system' => 'foo_platform',
                'server.address' => '127.0.0.1',
            ],
        ];
    }
}
