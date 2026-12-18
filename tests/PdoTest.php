<?php declare(strict_types=1);

namespace DavidLienhard;

use DavidLienhard\Database\Exceptions\DataTooLongException;
use DavidLienhard\Database\Exceptions\Exception as DatabaseException;
use DavidLienhard\Database\Parameter;
use DavidLienhard\Database\Pdo;
use DavidLienhard\Database\PdoResult;
use DavidLienhard\Database\ResultType;
use PHPUnit\Framework\TestCase;

class PdoTest extends TestCase
{
    private Pdo $db;

    protected function setUp() : void
    {
        $host = getenv("DATABASE_TEST_HOST");
        if ($host === false) {
            self::markTestSkipped("MySQL integration requires DATABASE_TEST_HOST");
        }
        self::assertTrue(extension_loaded("pdo_mysql"), "MySQL integration requires pdo_mysql");
        $this->db = new Pdo();
        $this->db->connect(
            $host,
            getenv("DATABASE_TEST_USER") ?: "root",
            getenv("DATABASE_TEST_PASSWORD") ?: "",
            getenv("DATABASE_TEST_NAME") ?: "database_test",
            (int) (getenv("DATABASE_TEST_PORT") ?: 3306)
        );
        $this->db->query("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        $this->db->query("CREATE TEMPORARY TABLE pdo_test (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(10), value DOUBLE NULL)");
    }

    public function testQueriesResultsAndPreparedReuse() : void
    {
        self::assertFalse($this->db->query(
            "INSERT INTO pdo_test (name, value) VALUES (?, ?)",
            new Parameter("s", "first"),
            new Parameter("d", 1.5)
        ));
        self::assertSame(1, $this->db->insert_id());
        self::assertSame(1, $this->db->affected_rows());
        self::assertFalse($this->db->execute(new Parameter("s", "second"), new Parameter("d", null)));
        $result = $this->db->query("SELECT id, name, value FROM pdo_test WHERE id > ? ORDER BY id", new Parameter("i", 0));
        self::assertInstanceOf(PdoResult::class, $result);
        self::assertSame(2, $result->num_rows());
        self::assertSame(2, $this->db->affected_rows());
        self::assertSame("first", $result->fetch_single_object()->getAsString("name"));
        self::assertSame([2, "second", null], $result->fetch_single_array(ResultType::num));
        self::assertSame("first", $result->resultAsString(0, "name"));
        $again = $this->db->execute(new Parameter("i", 1));
        self::assertInstanceOf(PdoResult::class, $again);
        self::assertSame("second", $again->fetch_single_array_assoc()["name"]);
        self::assertSame(6, $this->db->getTotalQueries());
        $numericName = $this->db->query("SELECT 42 AS `0`, 99 AS value");
        self::assertInstanceOf(PdoResult::class, $numericName);
        self::assertSame([0 => 42, "value" => 99], $numericName->fetch_single_array_assoc());
        self::assertTrue($numericName->data_seek(0));
        self::assertSame([42, 99], $numericName->fetch_single_array_num());
    }

    public function testTransactionsConnectionInformationAndEscaping() : void
    {
        $this->db->begin_transaction();
        $this->db->query("INSERT INTO pdo_test (name) VALUES (?)", new Parameter("s", "rollback"));
        $this->db->rollback();
        $result = $this->db->query("SELECT id FROM pdo_test");
        self::assertInstanceOf(PdoResult::class, $result);
        self::assertSame(0, $result->num_rows());
        $this->db->autocommit(false);
        $this->db->query("INSERT INTO pdo_test (name) VALUES (?)", new Parameter("s", "commit"));
        $this->db->commit();
        $this->db->autocommit(true);
        $this->db->ping();
        self::assertNotSame("", $this->db->client_info());
        self::assertNotSame("", $this->db->host_info());
        self::assertGreaterThan(0, $this->db->proto_info());
        self::assertNotSame("", $this->db->server_info());
        $result = $this->db->query("SELECT '".$this->db->escape("a'b\\c")."' AS value");
        self::assertInstanceOf(PdoResult::class, $result);
        self::assertSame("a'b\\c", $result->fetch_single_array_assoc()["value"]);
        $this->db->reconnect();
        $this->db->ping();
        $this->db->close();
        $this->expectException(\BadMethodCallException::class);
        $this->db->ping();
    }

    public function testErrorsAreTranslated() : void
    {
        try {
            $this->db->query("INSERT INTO pdo_test (name) VALUES (?)", new Parameter("s", "too long for column"));
            self::fail("Expected a data-too-long exception");
        } catch (DataTooLongException $e) {
            self::assertSame("name", $e->getColumnName());
            self::assertSame(1406, $this->db->errno());
            self::assertNotSame("", $this->db->errstr());
        }
        $this->expectException(DatabaseException::class);
        $this->db->query("SELECT missing FROM pdo_test");
    }

    public function testPreparedStatementCanRecoverFromMissingParameters() : void
    {
        try {
            $this->db->query("SELECT ? + ? AS total", new Parameter("i", 1));
            self::fail("Expected a parameter count error");
        } catch (DatabaseException $e) {
            self::assertNotSame("", $e->getMessage());
        }
        $result = $this->db->execute(new Parameter("i", 2), new Parameter("i", 3));
        self::assertInstanceOf(PdoResult::class, $result);
        self::assertSame(5.0, $result->fetch_single_array_assoc()["total"]);
        $again = $this->db->execute();
        self::assertInstanceOf(PdoResult::class, $again);
        self::assertSame(5.0, $again->fetch_single_array_assoc()["total"]);
    }
}
