# HowTos

## How to get the SpamAssassin headers

If you want to known why an email has been flagged as spam, you can't use the web interface and you'll have to resort to shell. Before that, you'll have to get the ID of the email (first column in the web interface).

1. Connect to your AgentJ server and go to the folder where AgentJ is installed.
2. Run the following command: `docker compose exec app ./bin/console agentj:messages:display EMAILID`. Replace `EMAILID` by the ID of the email.
3. Identify the `X-Spam-Status` header in the email body. In this header you have the list of tests that contributed to the scoring.

## How to import from LDAP connector from CLI

Accounts from LDAP directories are imported every 12h. If you want to force an import, from an LDAP directory with a lot of entries, you should run this from CLI.

1. Connect to your AgentJ server and go to the folder where AgentJ is installed.
2. Get the id of the connector by running the following command: `docker compose exec db sh -c 'mariadb -uroot -p$MYSQL_ROOT_PASSWORD -e "SELECT id, name FROM connector;" agentj'`. Modify the last `agentj` with your database name defined in the `.env` file.
3. To launch the import, launch the folowing command: `docker compose exec -u www-data app /var/www/agentj/bin/console agentj:import-ldap $ID`. Replace `$ID` by the ID of the connector.

## How to bulk enable/disable reports/human auth

Reports and human authentication can be enabled and disabled for each email account in AgentJ. If you want to bulk enable/disable these for all accounts in a group, you can do this from CLI.

1. Connect to your AgentJ server and go to the folder where AgentJ is installed.
2. Get id of the group by running the following command: `docker compose exec db sh -c 'mariadb -uroot -p$MYSQL_ROOT_PASSWORD -e "SELECT id, name FROM groups;" agentj`. Modify the last `agentj` with your database name defined in the `.env` file.
3. To modify:
    - Reports: `docker compose exec db sh -c 'mariadb -uroot -p$MYSQL_ROOT_PASSWORD -e "UPDATE users SET report=1 WHERE id IN (SELECT user_id FROM user_groups WHERE groups_id=$ID);"'`. Use `report=1` to enable reports sending, `report=0` to disable reports sending. Replace `$ID` by the ID of the group.
    - Human authentication: `docker compose exec db sh -c 'mariadb -uroot -p$MYSQL_ROOT_PASSWORD -e "UPDATE users SET bypass_human_auth=1 WHERE id IN (SELECT user_id FROM user_groups WHERE groups_id=$ID);"'`. Use `bypass_human_auth=1` to disable human authentication, `bypass_human_auth=0` to enable human authentication. Replace `$ID` by the ID of the group.

## How to rotate the logs of the containers

AgentJ doesn't configure the logging of its containers: Docker's daemon settings apply. With the default `json-file` driver, logs are never rotated, and the logs of the `smtp` and `amavis` containers can grow by several dozen MB per day (up to several GB over a few months).

You can either:

- configure the Docker daemon to rotate the logs, for instance with the [`local` driver](https://docs.docker.com/engine/logging/drivers/local/) or the [`journald` driver](https://docs.docker.com/engine/logging/drivers/journald/), by editing `/etc/docker/daemon.json` (e.g. `{"log-driver": "local"}`) and restarting Docker. Note that this only applies to containers created afterwards, so you need to recreate them with `docker compose up -d --force-recreate`;
- or override the logging settings of the AgentJ services in a `docker-compose.override.yml` file (or a file referenced by the `COMPOSE_FILE` variable), for instance:

    ```yaml
    services:
      smtp:
        logging:
          driver: json-file
          options:
            max-size: 50m
            max-file: "5"
    ```

    Repeat this for each service you want to rotate (at least `smtp` and `amavis`), then run `docker compose up -d`.
