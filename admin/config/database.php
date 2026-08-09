<?php
class Database {
    private $host = '31.11.39.158';
    private $dbname = 'Sql1800295_4';
    private $username = 'Sql1800295';
    private $password = 'GreaterPass123!';
    private $conn;

    public function __construct() {
        // Local dev override — gitignored, never pushed, never present on prod.
        $local = __DIR__ . '/database.local.php';
        if (file_exists($local)) {
            $override = require $local;
            $this->host     = $override['host']     ?? $this->host;
            $this->dbname   = $override['dbname']   ?? $this->dbname;
            $this->username = $override['username'] ?? $this->username;
            $this->password = $override['password'] ?? $this->password;
        }
    }

    public function getConnection() {
        $this->conn = null;
        try {
            $this->conn = new PDO(
                "mysql:host=" . $this->host . ";dbname=" . $this->dbname . ";charset=utf8mb4",
                $this->username,
                $this->password
            );
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch(PDOException $exception) {
            echo "Connection error: " . $exception->getMessage();
        }
        return $this->conn;
    }
}
?>