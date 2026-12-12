#!/bin/bash
# Runs once, when the MySQL volume is initialised: a separate database for the test suite.
set -e
docker_process_sql --database=mysql <<-SQL
    CREATE DATABASE IF NOT EXISTS \`testing\`;
    GRANT ALL PRIVILEGES ON \`testing\`.* TO '${MYSQL_USER}'@'%';
SQL
