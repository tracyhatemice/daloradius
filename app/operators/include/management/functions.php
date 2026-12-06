<?php
/*
 *********************************************************************************************************
 * daloRADIUS - RADIUS Web Platform
 * Copyright (C) 2007 - Liran Tal <liran@lirantal.com> All Rights Reserved.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place - Suite 330, Boston, MA  02111-1307, USA.
 *
 *********************************************************************************************************
 *
 * Description:    provides common functions
 *
 * Authors:        Filippo Lauria <filippo.lauria@iit.cnr.it>
 *
 *********************************************************************************************************
 */

// prevent this file to be directly accessed
if (strpos($_SERVER['PHP_SELF'], '/include/management/functions.php') !== false) {
    header('Location: ../../index.php');
    exit;
}

include_once dirname(__DIR__, 3) . '/common/includes/portal_password.php';

function get_table_column_names(PDO $dbSocket, $table_name, $fallback_columns=array()) {
    require_once __DIR__ . '/read_helpers_pdo.php';
    try {
        $quoted = dalo_read_identifier($dbSocket, $table_name);
        if ($dbSocket->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $columns = dalo_read_statement($dbSocket, "SHOW COLUMNS FROM $quoted")->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $columns = dalo_read_statement($dbSocket,
                'SELECT column_name FROM information_schema.columns WHERE table_schema=current_schema() AND table_name=? ORDER BY ordinal_position',
                array($table_name))->fetchAll(PDO::FETCH_COLUMN);
        }
        $columns = array_values(array_filter($columns, function ($column) {
            return is_string($column) && preg_match('/^[A-Za-z0-9_]+$/', $column);
        }));
        return $columns ?: $fallback_columns;
    } catch (Throwable $error) {
        error_log('Column read failed: ' . get_class($error));
        return $fallback_columns;
    }
}

function get_accounting_custom_query_options(PDO $dbSocket, $radacct_table, $fallback_all, $fallback_default) {
    $all = get_table_column_names($dbSocket, $radacct_table, $fallback_all);
    $default = array_values(array_intersect($fallback_default, $all));

    if (count($default) == 0) {
        $default = array_slice($all, 0, min(10, count($all)));
    }

    return array($all, $default);
}



function insert_single_attribute(PDO $dbSocket, $subject, $attribute, $op, $value, $table_index='CONFIG_DB_TBL_RADCHECK') {
    global $configValues, $logDebugSQL;

    require_once __DIR__ . '/../../library/user_create.php';
    return dalo_create_attribute($dbSocket,$configValues,$subject,$attribute,$op,$value,$table_index);
}

// give an open $dbSocket and a $username,
// returns true if the provided username is found
// in the radcheck table, if $table_index is not provided
// otherwise in the table associated with $table_index
// in the $convigValues array
function user_exists(PDO $dbSocket, $username, $table_index='CONFIG_DB_TBL_RADCHECK') {
    require_once __DIR__ . '/read_helpers_pdo.php';
    global $configValues, $logDebugSQL;
    $table = dalo_read_table($dbSocket, $configValues, $table_index);
    $sql = "SELECT COUNT(DISTINCT(username)) FROM $table WHERE username=?";
    $logDebugSQL .= "$sql;\n";
    return dalo_read_statement($dbSocket, $sql, array(trim($username)))->fetchColumn() > 0;
}

if (!defined('DALO_DISABLED_USERS_GROUP')) {
    define('DALO_DISABLED_USERS_GROUP', 'daloRADIUS-Disabled-Users');
}
if (!defined('DALO_DISABLED_USERS_GROUP_PRIORITY')) {
    define('DALO_DISABLED_USERS_GROUP_PRIORITY', -1);
}

function is_disabled_users_group($groupname) {
    return trim($groupname) === DALO_DISABLED_USERS_GROUP;
}

function normalize_user_group_priority($groupname, $priority=0) {
    if (is_disabled_users_group($groupname)) {
        return DALO_DISABLED_USERS_GROUP_PRIORITY;
    }

    $priority = intval($priority);
    return ($priority < 0) ? 0 : $priority;
}

// give an open $dbSocket, an $username and an array of groupnames
// inserts (if possible) an user-group mapping for each groupname
function insert_multiple_user_group_mappings(PDO $dbSocket, $username, $groupnames) {
    global $configValues, $logDebugSQL;

    require_once __DIR__ . '/groupMappingsPdo.php';
    return dalo_mapping_insert_many($dbSocket, $configValues, $username, $groupnames);
}

function add_info(PDO $dbSocket, $username, $params, $allowedFields, $skipFields, $table_index,
                  $sensitiveFields = array()) {
    global $configValues, $logDebugSQL;

    require_once __DIR__ . '/../../library/user_create.php';
    return dalo_create_info($dbSocket,$configValues,$username,$params,$allowedFields,$skipFields,$table_index,false);
}

function add_user_info(PDO $dbSocket, $username, $params) {
    $allowedFields = array(
                            "id", "username", "firstname", "lastname", "email", "department", "company", "workphone",
                            "homephone", "mobilephone", "address", "city", "state", "country", "zip", "notes",
                            "changeuserinfo", "portalloginpassword", "enableportallogin", "creationdate",
                            "creationby", "updatedate", "updateby"
                          );

    $skipFields = array( "id", "username" );

    if (array_key_exists('portalloginpassword', $params)) {
        if ($params['portalloginpassword'] === '') {
            unset($params['portalloginpassword']);
        } else {
            $params['portalloginpassword'] = dalo_portal_password_hash($params['portalloginpassword']);
            if ($params['portalloginpassword'] === false) {
                throw new RuntimeException('Could not hash portal password');
            }
        }
    }

    return add_info($dbSocket, $username, $params, $allowedFields, $skipFields,
                    'CONFIG_DB_TBL_DALOUSERINFO', array('portalloginpassword'));
}

function user_portal_password_is_set(PDO $dbSocket, $username) {
    require_once __DIR__ . '/read_helpers_pdo.php';
    global $configValues;
    try {
        $table = dalo_read_table($dbSocket, $configValues, 'CONFIG_DB_TBL_DALOUSERINFO');
        $sql = "SELECT COUNT(id) FROM $table WHERE username=? AND portalloginpassword IS NOT NULL AND portalloginpassword<>''";
        return (int) dalo_read_statement($dbSocket, $sql, array($username))->fetchColumn() === 1;
    } catch (Throwable $error) {
        error_log('Portal presence read failed: ' . get_class($error));
        return false;
    }
}

function add_user_billing_info(PDO $dbSocket, $username, $params) {
    $allowedFields = array(
                            "id", "username", "planName", "hotspot_id", "hotspotlocation", "contactperson", "company",
                            "email", "phone", "address", "city", "state", "country", "zip", "paymentmethod", "cash",
                            "creditcardname", "creditcardnumber", "creditcardverification", "creditcardtype",
                            "creditcardexp", "notes", "changeuserbillinfo", "lead", "coupon", "ordertaker", "billstatus",
                            "lastbill", "nextbill", "nextinvoicedue", "billdue", "postalinvoice", "faxinvoice",
                            "emailinvoice", "batch_id", "creationdate", "creationby", "updatedate", "updateby"
                          );

    $skipFields = array( "id", "username" );

    return add_info($dbSocket, $username, $params, $allowedFields, $skipFields, 'CONFIG_DB_TBL_DALOUSERBILLINFO');
}

/**
 * Extracts a valid IP address from a calling station ID string.
 * Handles various formats like:
 * - ::ffff:123.123.123.123 -> 123.123.123.123
 * - 123.123.123.123 =5B4500=5D -> 123.123.123.123
 * - 2408:8207:8207:8207:8207:8207:8207:8af=5B4500=5D -> 2408:8207:8207:8207:8207:8207:8207:8af
 *
 * @param string $callingStationId The raw calling station ID string
 * @return string|null The extracted IP address or null if not valid
 */
function extract_ip_from_calling_station_id($callingStationId) {
    if (empty($callingStationId)) {
        return null;
    }

    $ip = $callingStationId;

    // Remove ::ffff: prefix (IPv4-mapped IPv6 address)
    if (stripos($ip, '::ffff:') === 0) {
        $ip = substr($ip, 7);
    }

    // Remove trailing encoded data like =5B4500=5D or similar patterns
    $ip = preg_replace('/[=\s].*$/', '', $ip);

    // Trim whitespace
    $ip = trim($ip);

    // Validate as IPv4 or IPv6
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6)) {
        return $ip;
    }

    return null;
}

/**
 * Looks up the geolocation (city) for a given IP address.
 *
 * @param string $ip The IP address to look up
 * @return string The city name or empty string if lookup fails
 */
function geoip_lookup_city($ip) {
    if (empty($ip)) {
        return "";
    }

    // Use file_get_contents with a short timeout
    $context = stream_context_create([
        'http' => [
            'timeout' => 2,
            'ignore_errors' => true
        ]
    ]);

    // Try City.Names.en filter first
    $url = sprintf("http://geoip/lookup/city?ip=%s&filter=City.Names.en", urlencode($ip));
    $result = @file_get_contents($url, false, $context);

    if ($result === false) {
        return "";
    }

    // Remove quotes from the response
    $result = trim($result, " \t\n\r\0\x0B\"'");

    // If city filter is not available, fallback to country filter
    // Check for JSON error format from geoip API
    $json_data = json_decode($result, true);
    if (is_array($json_data) && isset($json_data['error']) && 
        strpos($json_data['error'], 'Invalid filter path') !== false) {
        $url = sprintf("http://geoip/lookup/country?ip=%s&filter=Country.Names.en", urlencode($ip));
        $result = @file_get_contents($url, false, $context);

        if ($result === false) {
            return "";
        }

        // Remove quotes from the response
        $result = trim($result, " \t\n\r\0\x0B\"'");
    }

    return $result;
}
