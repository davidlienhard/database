<?php declare(strict_types=1);

namespace DavidLienhard\Database;

use DavidLienhard\Database\Exceptions\Exception as DatabaseException;
use DavidLienhard\Database\Exceptions\NoRowsException;

/**
 * A buffered PDO result.
 */
class PdoResult implements ResultInterface
{
    /** @var array<int, array<int|string, int|float|string|bool|null>> */
    private array $rows;
    private int $offset = 0;
    /** @var list<string>|null */
    private array|null $columns;

    /**
     * @param \mysqli_result|array<int, array<int|string, int|float|string|bool|null>> $result
     * @param list<string>|null $columns Column names for numeric PDO rows.
     */
    public function __construct(\mysqli_result|array $result, array|null $columns = null)
    {
        if (!is_array($result)) {
            throw new \TypeError("parameter \$result must be an array");
        }
        $this->rows = $result;
        $this->columns = $columns;
    }

    /** @return array<int|string, int|float|string|bool|null>|null */
    public function fetch_array(ResultTypeInterface $resultType = ResultType::assoc) : array|null
    {
        if (!isset($this->rows[$this->offset])) {
            return null;
        }
        $row = $this->rows[$this->offset];
        $this->offset++;
        if ($this->columns !== null) {
            $assoc = [];
            $both = [];
            foreach ($this->columns as $index => $column) {
                $value = $row[$index];
                $assoc[$column] = $value;
                $both[$index] = $value;
                $both[$column] = $value;
            }
            return match ($resultType) {
                ResultType::assoc => $assoc,
                ResultType::num => $row,
                default => $both,
            };
        }
        return match ($resultType) {
            ResultType::assoc => array_filter($row, "is_string", ARRAY_FILTER_USE_KEY),
            ResultType::num => array_filter($row, "is_int", ARRAY_FILTER_USE_KEY),
            default => $row,
        };
    }

    /** @return array<int|string, int|float|string|bool|null>|null */
    public function fetch_array_assoc() : array|null
    {
        $row = $this->fetch_array(ResultType::assoc);
        return $row;
    }

    /** @return array<int|string, int|float|string|bool|null>|null */
    public function fetch_assoc() : array|null
    {
        trigger_error("method PdoResult\\fetch_assoc() is deprecated as of version 3.0.0", E_USER_DEPRECATED);
        return $this->fetch_array_assoc();
    }

    /** @return array<int, int|float|string|bool|null>|null */
    public function fetch_array_num() : array|null
    {
        $row = $this->fetch_array(ResultType::num);
        /** @var array<int, int|float|string|bool|null>|null $row */
        return $row;
    }

    /** @return array<int, int|float|string|bool|null>|null */
    public function fetch_row() : array|null
    {
        trigger_error("method PdoResult\\fetch_row() is deprecated as of version 3.0.0", E_USER_DEPRECATED);
        return $this->fetch_array_num();
    }

    public function fetch_object(ResultTypeInterface $resultType = ResultType::assoc) : RowInterface|null
    {
        $row = $this->fetch_array($resultType);
        return $row === null ? null : new Row($row, $resultType);
    }

    /** @return array<int|string, int|float|string|bool|null> */
    public function fetch_single_array(ResultTypeInterface $resultType = ResultType::assoc) : array
    {
        return $this->fetch_array($resultType) ?? throw new NoRowsException("no more rows to fetch");
    }

    /** @return array<int|string, int|float|string|bool|null> */
    public function fetch_single_array_assoc() : array
    {
        return $this->fetch_array_assoc() ?? throw new NoRowsException("no more rows to fetch");
    }

    /** @return array<int, int|float|string|bool|null> */
    public function fetch_single_array_num() : array
    {
        return $this->fetch_array_num() ?? throw new NoRowsException("no more rows to fetch");
    }

    public function fetch_single_object(ResultTypeInterface $resultType = ResultType::assoc) : RowInterface
    {
        return $this->fetch_object($resultType) ?? throw new NoRowsException("no more rows to fetch");
    }

    public function num_rows() : int
    {
        return count($this->rows);
    }

    /** @return array<int, array<int|string, int|float|string|bool|null>> */
    public function fetch_all_array(ResultTypeInterface $resultType = ResultType::assoc) : array
    {
        $rows = [];
        while (($row = $this->fetch_array($resultType)) !== null) {
            $rows[] = $row;
        }
        return $rows;
    }

    /** @return array<int, RowInterface> */
    public function fetch_all_object(ResultTypeInterface $resultType = ResultType::assoc) : array
    {
        return array_map(fn (array $row) => new Row($row, $resultType), $this->fetch_all_array($resultType));
    }

    public function data_seek(int $offset) : bool
    {
        if ($offset < 0 || $offset >= count($this->rows)) {
            return false;
        }
        $this->offset = $offset;
        return true;
    }

    public function free() : void
    {
        $this->rows = [];
        $this->offset = 0;
    }

    public function result(int $row, string $field) : string|int|float|bool|null
    {
        if (!$this->data_seek($row)) {
            throw new DatabaseException("unable to fetch assoc array");
        }
        $data = $this->fetch_single_array_assoc();
        if (!array_key_exists($field, $data)) {
            throw new DatabaseException("field '".$field."' does not exist");
        }
        return $data[$field];
    }

    public function resultAsInt(int $row, string $field) : int
    {
        return intval($this->result($row, $field));
    }

    public function resultAsNullableInt(int $row, string $field) : int|null
    {
        $value = $this->result($row, $field);
        return $value === null ? null : intval($value);
    }

    public function resultAsFloat(int $row, string $field) : float
    {
        return floatval($this->result($row, $field));
    }

    public function resultAsNullableFloat(int $row, string $field) : float|null
    {
        $value = $this->result($row, $field);
        return $value === null ? null : floatval($value);
    }

    public function resultAsString(int $row, string $field) : string
    {
        return strval($this->result($row, $field));
    }

    public function resultAsNullableString(int $row, string $field) : string|null
    {
        $value = $this->result($row, $field);
        return $value === null ? null : strval($value);
    }

    public function resultAsBool(int $row, string $field) : bool
    {
        return boolval($this->result($row, $field));
    }

    public function resultAsNullableBool(int $row, string $field) : bool|null
    {
        $value = $this->result($row, $field);
        return $value === null ? null : boolval($value);
    }
}
