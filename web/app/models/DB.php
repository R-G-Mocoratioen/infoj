<?php

class DB {
	public static function init() {
		global $uojMySQL;
		mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
		$config = UOJConfig::$data['database'];
		$uojMySQL = mysqli_connect($config['host'], $config['username'], $config['password'], $config['database'], $config['port'] ?? 3306);
		mysqli_set_charset($uojMySQL, 'utf8mb4');
	}
	public static function escape($str) {
		global $uojMySQL;
		return mysqli_real_escape_string($uojMySQL, $str ?? '');
	}
	public static function fetch($r, $opt = MYSQLI_ASSOC) {
		global $uojMySQL;
		return mysqli_fetch_array($r, $opt);
	}
	
	public static function query($q) {
		global $uojMySQL;
		return mysqli_query($uojMySQL, $q);
	}
	public static function update($q) {
		global $uojMySQL;
		return mysqli_query($uojMySQL, $q);
	}
	public static function insert($q) {
		global $uojMySQL;
		return mysqli_query($uojMySQL, $q);
	}
	public static function insert_id() {
		global $uojMySQL;
		return mysqli_insert_id($uojMySQL);
	}
		
	public static function delete($q) {
		global $uojMySQL;
		return mysqli_query($uojMySQL, $q);
	}
	public static function select($q) {
		global $uojMySQL;
		return mysqli_query($uojMySQL, $q);
	}
	public static function selectAll($q, $opt = MYSQLI_ASSOC) {
		global $uojMySQL;
		$res = array();
		$qr = mysqli_query($uojMySQL, $q);
		while ($row = mysqli_fetch_array($qr, $opt)) {
			$res[] = $row;
		}
		return $res;
	}
	public static function selectFirst($q, $opt = MYSQLI_ASSOC) {
		global $uojMySQL;
		return mysqli_fetch_array(mysqli_query($uojMySQL, $q), $opt);
	}
	public static function selectCount($q) {
		global $uojMySQL;
		list($cnt) = mysqli_fetch_array(mysqli_query($uojMySQL, $q), MYSQLI_NUM);
		return $cnt;
	}
	
	public static function checkTableExists($name) {
		$name = self::escape($name);
		return self::selectFirst("select 1 from information_schema.TABLES where TABLE_SCHEMA = DATABASE() and TABLE_NAME = '$name' limit 1") !== null;
	}
	
	public static function num_rows() {
		global $uojMySQL;
		return mysqli_num_rows($uojMySQL);
	}
	public static function affected_rows() {
		global $uojMySQL;
		return mysqli_affected_rows($uojMySQL);
	}
}
