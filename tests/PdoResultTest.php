<?php declare(strict_types=1);

namespace DavidLienhard;

use DavidLienhard\Database\Exceptions\Exception as DatabaseException;
use DavidLienhard\Database\Exceptions\NoRowsException;
use DavidLienhard\Database\PdoResult;
use DavidLienhard\Database\ResultType;
use PHPUnit\Framework\TestCase;

class PdoResultTest extends TestCase
{
    public function testFetchSeekAndConversions() : void
    {
        $result = new PdoResult([
            [0 => 1, "id" => 1, 1 => null, "value" => null],
            [0 => 2, "id" => 2, 1 => "3.5", "value" => "3.5"],
        ]);
        self::assertSame(2, $result->num_rows());
        self::assertSame(["id" => 1, "value" => null], $result->fetch_array_assoc());
        self::assertSame([2, "3.5"], $result->fetch_array_num());
        self::assertNull($result->fetch_object());
        self::assertTrue($result->data_seek(0));
        self::assertSame([0 => 1, "id" => 1, 1 => null, "value" => null], $result->fetch_array(ResultType::both));
        self::assertNull($result->resultAsNullableInt(0, "value"));
        self::assertSame(3.5, $result->resultAsFloat(1, "value"));
        self::assertFalse($result->data_seek(2));
        self::assertTrue($result->data_seek(0));
        self::assertSame(1, $result->fetch_single_object()->getAsInt("id"));
        self::assertSame([["id" => 2, "value" => "3.5"]], $result->fetch_all_array());
        $result->free();
        self::assertSame(0, $result->num_rows());
        $this->expectException(NoRowsException::class);
        $result->fetch_single_array();
    }

    public function testMissingFieldThrows() : void
    {
        $result = new PdoResult([[0 => 1, "id" => 1]]);
        $this->expectException(DatabaseException::class);
        $result->result(0, "missing");
    }
}
