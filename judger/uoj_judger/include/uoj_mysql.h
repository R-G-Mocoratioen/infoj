#ifndef INFOJ_UOJ_MYSQL_H
#define INFOJ_UOJ_MYSQL_H

#include <mysql.h>
#include <cstdio>
#include <cstdlib>
#include <array>
#include <fstream>
#include <string>

// Trusted custom judges inherit private deployment settings from start_judger.py.
// A TCP address also works when MySQL lives in a different filesystem/container.
inline MYSQL* uoj_mysql_connect(MYSQL* connection) {
    const char* host = std::getenv("INFOJ_DB_HOST");
    const char* user = std::getenv("INFOJ_DB_USER");
    const char* password = std::getenv("INFOJ_DB_PASSWORD");
    const char* database = std::getenv("INFOJ_DB_NAME");
    const char* port = std::getenv("INFOJ_DB_PORT");
    std::array<std::string, 5> settings;
    if (!host || !user || !password || !database) {
        std::ifstream private_settings("/opt/uoj/judger/.database.conf", std::ios::binary);
        for (std::string& setting : settings) {
            if (!std::getline(private_settings, setting, '\0')) {
                std::fprintf(stderr, "Custom judger database settings are missing\n");
                return nullptr;
            }
        }
        host = settings[0].c_str(); user = settings[1].c_str();
        password = settings[2].c_str(); database = settings[3].c_str();
        port = settings[4].c_str();
    }
    MYSQL* result = mysql_real_connect(connection, host, user, password, database,
        port ? static_cast<unsigned int>(std::strtoul(port, nullptr, 10)) : 3306,
        nullptr, 0);
    if (!result) {
        std::fprintf(stderr, "Custom judger MySQL error %u: %s\n",
            mysql_errno(connection), mysql_error(connection));
    }
    return result;
}

#endif
