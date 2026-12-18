<?php declare(strict_types=1);

namespace DavidLienhard\Database;

use DavidLienhard\Database\Exceptions\DataTooLongException;
use DavidLienhard\Database\Exceptions\Exception as DatabaseException;
use DavidLienhard\Database\Exceptions\OutOfRangeException;

/**
 * MySQL database connection using PDO and the pdo_mysql driver.
 */
class Pdo implements DatabaseInterface
{
    private \PDO|null $pdo = null;
    private \PDOStatement|null $stmt = null;
    /** @var array{string, string, string, string, int|null, string, string}|null */
    private array|null $connection = null;
    private int|null $boundCount = null;
    private int $affectedRows = -1;
    private int $errorNumber = 0;
    private string $errorString = "";
    private float $dbTime = 0;
    private int $totalQueries = 0;

    public function connect(
        string $host,
        string $user,
        string $pass,
        string $dbname,
        int|null $port = null,
        string $charset = "utf8mb4",
        string $collation = "utf8mb4_unicode_ci"
    ) : void {
        if (strpbrk($host, ";\0") !== false || strpbrk($dbname, ";\0") !== false ||
            !preg_match('/\A[a-zA-Z0-9_]+\z/', $charset) ||
            !preg_match('/\A[a-zA-Z0-9_]+\z/', $collation)
        ) {
            throw new \InvalidArgumentException("invalid connection settings");
        }

        $dsn = "mysql:host=".$host.";dbname=".$dbname.";charset=".$charset;
        if ($port !== null) {
            $dsn .= ";port=".$port;
        }
        try {
            $pdo = new \PDO($dsn, $user, $pass, [
                \PDO::ATTR_ERRMODE          => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            $pdo->exec("SET NAMES '".$charset."' COLLATE '".$collation."'");
            $this->stmt = null;
            $this->pdo = $pdo;
            $this->connection = [$host, $user, $pass, $dbname, $port, $charset, $collation];
            $this->boundCount = null;
            $this->affectedRows = -1;
            $this->errorNumber = 0;
            $this->errorString = "";
        } catch (\PDOException $e) {
            $this->throwException($e);
        }
    }

    public function reconnect() : void
    {
        $this->checkConnected();
        if ($this->connection === null) {
            throw new DatabaseException("connection settings are unavailable");
        }
        $this->connect(...$this->connection);
    }

    public function close() : void
    {
        $this->checkConnected();
        $this->stmt = null;
        $this->pdo = null;
        $this->connection = null;
    }

    public function autocommit(bool $mode) : void
    {
        $this->command("SET autocommit = ".($mode ? "1" : "0"));
    }

    public function begin_transaction() : void
    {
        $this->command("START TRANSACTION");
    }

    public function commit() : void
    {
        $this->command("COMMIT");
    }

    public function rollback() : void
    {
        $this->command("ROLLBACK");
    }

    private function command(string $sql) : void
    {
        $pdo = $this->checkConnected();
        $start = microtime(true);
        try {
            $pdo->exec($sql);
            $this->errorNumber = 0;
            $this->errorString = "";
        } catch (\PDOException $e) {
            $this->throwException($e);
        } finally {
            $this->dbTime += microtime(true) - $start;
        }
    }

    public function query(string $query, ParameterInterface ...$parameters) : PdoResult|bool
    {
        $pdo = $this->checkConnected();
        try {
            $this->stmt = $pdo->prepare($query);
            $this->boundCount = null;
        } catch (\PDOException $e) {
            $this->stmt = null;
            $this->affectedRows = -1;
            $this->throwException($e);
        }
        return $this->execute(...$parameters);
    }

    public function execute(ParameterInterface ...$parameters) : PdoResult|bool
    {
        $this->checkConnected();
        if ($this->stmt === null) {
            throw new DatabaseException("saved statement is invalid");
        }
        if (count($parameters) > 0 && $this->boundCount !== null && count($parameters) !== $this->boundCount) {
            throw new DatabaseException("parameter count does not match the saved statement");
        }

        $start = microtime(true);
        try {
            $index = 1;
            foreach ($parameters as $parameter) {
                $value = $parameter->getValue();
                $type = $parameter->getType();
                if (!in_array($type, ["i", "d", "s", "b"], true)) {
                    throw new \InvalidArgumentException("invalid parameter type");
                }
                $pdoType = match (true) {
                    $value === null => \PDO::PARAM_NULL,
                    $type === "i" => \PDO::PARAM_INT,
                    default => \PDO::PARAM_STR,
                };
                $value = match (true) {
                    $value === null => null,
                    $type === "i" => intval($value),
                    $type === "d" => strval(floatval($value)),
                    default => strval($value),
                };
                $this->stmt->bindValue($index, $value, $pdoType);
                $index++;
            }
            $this->stmt->execute();
            if (count($parameters) > 0) {
                $this->boundCount = count($parameters);
            }
            $result = false;
            if ($this->stmt->columnCount() > 0) {
                $columns = [];
                for ($column = 0; $column < $this->stmt->columnCount(); $column++) {
                    $meta = $this->stmt->getColumnMeta($column);
                    if ($meta === false || !isset($meta["name"]) || !is_string($meta["name"])) {
                        throw new DatabaseException("unable to retrieve column name");
                    }
                    $columns[] = $meta["name"];
                }
                $rows = [];
                while (($row = $this->stmt->fetch(\PDO::FETCH_NUM)) !== false) {
                    if (!is_array($row)) {
                        throw new DatabaseException("invalid database row");
                    }
                    foreach ($row as $value) {
                        if (!is_scalar($value) && $value !== null) {
                            throw new DatabaseException("invalid database field value");
                        }
                    }
                    $rows[] = $row;
                }
                $result = new PdoResult($rows, $columns);
                $this->affectedRows = $result->num_rows();
            } else {
                $this->affectedRows = $this->stmt->rowCount();
            }//end if
            $this->errorNumber = 0;
            $this->errorString = "";
            $this->totalQueries++;
            return $result;
        } catch (\PDOException $e) {
            $this->affectedRows = -1;
            $this->throwException($e);
        } finally {
            $this->dbTime += microtime(true) - $start;
        }//end try
    }

    public function ping() : void
    {
        $this->command("DO 1");
    }

    public function insert_id() : int|string
    {
        try {
            $id = $this->checkConnected()->lastInsertId();
            if ($id === false || $id === "0") {
                throw new DatabaseException("no auto increment id is available at this point");
            }
            return strlen($id) < strlen((string) PHP_INT_MAX) ||
                (strlen($id) === strlen((string) PHP_INT_MAX) && strcmp($id, (string) PHP_INT_MAX) <= 0)
                ? (int) $id : $id;
        } catch (\PDOException $e) {
            $this->throwException($e);
        }
    }

    public function affected_rows() : int
    {
        $this->checkConnected();
        return $this->affectedRows;
    }

    public function escape(string $string) : string
    {
        try {
            $quoted = $this->checkConnected()->quote($string);
            if ($quoted === false) {
                throw new DatabaseException("unable to escape string");
            }
            return substr($quoted, 1, -1);
        } catch (\PDOException $e) {
            $this->throwException($e);
        }
    }

    private function attribute(int $attribute) : string
    {
        try {
            $value = $this->checkConnected()->getAttribute($attribute);
            if (!is_string($value)) {
                throw new DatabaseException("invalid connection attribute");
            }
            return $value;
        } catch (\PDOException $e) {
            $this->throwException($e);
        }
    }

    public function client_info() : string
    {
        return $this->attribute(\PDO::ATTR_CLIENT_VERSION);
    }

    public function host_info() : string
    {
        return $this->attribute(\PDO::ATTR_CONNECTION_STATUS);
    }

    public function proto_info() : int
    {
        try {
            $result = $this->checkConnected()->query("SELECT @@protocol_version");
            if ($result === false) {
                throw new DatabaseException("unable to retrieve protocol version");
            }
            return (int) $result->fetchColumn();
        } catch (\PDOException $e) {
            $this->throwException($e);
        }
    }

    public function server_info() : string
    {
        return $this->attribute(\PDO::ATTR_SERVER_VERSION);
    }

    public function size(string|null $dbname = null) : int
    {
        $this->checkConnected();
        $dbname ??= $this->connection[3] ?? "";
        if ($dbname === "") {
            throw new DatabaseException("no database name is set");
        }
        $result = $this->query("SHOW TABLE STATUS FROM `".str_replace("`", "``", $dbname)."`");
        if (!$result instanceof PdoResult) {
            throw new DatabaseException("unable to fetch tables in database");
        }
        $size = 0;
        while (($row = $result->fetch_array_assoc()) !== null) {
            $size += intval($row["Data_length"]) + intval($row["Index_length"]);
        }
        return $size;
    }

    public function errno() : int
    {
        $this->checkConnected();
        return $this->errorNumber;
    }

    public function errstr() : string
    {
        $this->checkConnected();
        return $this->errorString;
    }

    public function getDbTime() : float
    {
        return $this->dbTime;
    }

    public function getTotalQueries() : int
    {
        return $this->totalQueries;
    }

    private function checkConnected() : \PDO
    {
        return $this->pdo ?? throw new \BadMethodCallException("database is not connected; use connect() first");
    }

    private function throwException(\PDOException $e) : never
    {
        $code = $e->errorInfo[1] ?? $e->getCode();
        $this->errorNumber = is_int($code) || is_string($code) ? (int) $code : 0;
        $this->errorString = $e->getMessage();
        $message = $e->getMessage();
        if (preg_match("/Data too long for column '([^']+)' at row (\\d+)/", $message, $matches)) {
            throw new DataTooLongException($matches[1], (int) $matches[2], $message, $this->errorNumber, $e);
        }
        if (preg_match("/Out of range value for column '([^']+)' at row (\\d+)/", $message, $matches)) {
            throw new OutOfRangeException($matches[1], (int) $matches[2], $message, $this->errorNumber, $e);
        }
        throw new DatabaseException($message, $this->errorNumber, $e);
    }
}
