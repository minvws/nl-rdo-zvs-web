# Zaakvolgsysteem (ZVS)

The Ministry of Health, Welfare and Sport (VWS) processes Woo requests as well as objections and appeals through the Directorate for Legislation and Legal Affairs (WJZ) and the Program Directorate for Transparency (PDO).

iRealisatie is developing a modern case management system to support these processes. It will handle workflows for Woo, objections, and appeals, automatically monitor deadlines, enable document search and reuse, and provide dashboards on workload and processing times. This secure web application will give management better insight, improve efficiency and compliance, and ensure timely and accurate reporting for VWS.

## Getting started

### Prerequisites

-   An up-to-date [Docker (Desktop)](https://www.docker.com/products/docker-desktop/) installation

### Setup

1. Clone this repository: git clone git@github.com:minvws/nl-rdo-zvs-web-private.git zvs
2. Cd into the newly created `zvs` folder: `cd zvs`
3. Open a new terminal at the root of this folder
4. Create an `.env` file by copying the `./.env.example` to `./.env`: `cp .env.example .env`
4. Create an `.env.robot` file by copying the `./.env.robot.example` to `./.env.robot`: `cp .env.robot.example .env.robot`
5. Setup docker using laravel/sail by running:

    ```
    docker run --rm \
        -u "$(id -u):$(id -g)" \
        -v "$(pwd):/var/www/html" \
        -w /var/www/html \
        -e TELESCOPE_ENABLED=false \
        composer:latest \
        composer install --ignore-platform-reqs
    ```

> [!NOTE]  
> You might see a warning about a missing connection pgsql driver (database) and a `telescope_entries` table related query. The migrations (step 9) will fix this issue. You can ignore it for now.


#### Quick start with Task

If you have [Task](https://taskfile.dev) installed, after cloning and `cd zvs` you can set everything up with `task init` (creates `.env`, installs dependencies, starts the containers, builds the frontend and seeds the database). Day to day, use `task docker:up` to start the app. Run `task --list` to see all available tasks.

> [!WARNING]
> Do not run `sail up -d` without a service name: that also builds the `e2e-tests` image, which is only needed for the end-to-end tests. Use `task docker:up` or `sail up -d laravel.test`.

#### installing the application in sail

   For more information see: https://laravel.com/docs/12.x/sail#installing-sail-into-existing-applications

   (The steps below assume you have an alias for `./vendor/bin/sail`, if not run: `alias sail=./vendor/bin/sail`)

1. Start the container by running `sail up -d laravel.test`
2. Run `sail npm install && sail npm run build` to build the node environment
3. Run `sail artisan key:generate` to generate a new application key
4. Run `sail artisan migrate:fresh --seed` to (re)run all migrations and default seeder

The seeder uses a production export of departments, petition types and statuses, see [docs/seed-data.md](docs/seed-data.md) to refresh it.

##### run MinIO (in sail) for data storage

MinIO is a high-performance, S3-compatible object storage solution, we use it to store uploaded files and exports.

> [!NOTE]  
> MinIO is not required to run the application for local development.
>> ```
>> # for local development only, if not using MinIO, add the following lines to your .env file:
>> UPLOADS_DRIVER=local
>> EXPORTS_DRIVER=local
>> ```
> See `.env.example` for more information on how to configure the application to use MinIO

1. If not done already, copy the environment variables to your `.env` file from the `.env.example` file.
2. Run `sail up -d minio` to start the MinIO server
3. Run `sail artisan minio:setup` to create the MinIO buckets
4. Browse to [http://localhost:9001](http://localhost:9001/) for the MinIO dashboard
5. The default user/password combination is `minioadmin` / `minioadmin`

#### add local development .env vars

For development, the following env var settings wil be helpful:

```
# dev env vars:

# the local env uses mailpit, any from email adres will do
OUTBOX_SMTP_FROM=foo@bar.nl

# the application will accept any OTP when prompted
ONE_TIME_PASSWORD_DRIVER=fake

# jobs will by executed synchronously, no need to listen to any queues
QUEUE_CONNECTION=sync

# allows telescope from rendering css (/telescope)
CSP_ENABLED=false
```

#### run the application in your browser

1. Browse to [http://localhost/](http://localhost/) and see the login screen
2. The default seeded user/password combination is `admin@minvws.nl` / `admin`
3. You can use any 6 digits OTP code to login


#### Running tests in your dev-env

Each command below also has a Task equivalent: `task test:db:create`, `task test:db:reset`, `task test:quality`, `task test`, `task test:dev`.

In order to run the test suite in your dev env. Simply use sail to run the quality assurance tests on your
docker container:

```bash
# start by creating a test database (for phpunit tests in non-parallel mode)
$ sail composer reset-test-db
```

The tests do run in parallel mode. You need to reset the test databases only one time:

```bash
$ sail composer test-reset
```

From now on, you can always run the test suite. 

```bash
$ sail composer quality
```

Or just the PHPUnit tests:

```bash
$ sail composer test
```

#### Running end-to-end tests

See the [robot/README.md](./robot/README.md) for instructions on setting up and running the end-to-end tests.

#### Building the manual

The manual is located in the `manual` folder and is built with [Sphinx](https://www.sphinx-doc.org/).

### Feature flags

If you need to enable or disable feature flags, you can do so by setting these variables in your `.env` file:

```
TERM_ENGINE_V2_ENABLED=true|false
PETITION_VARIANT_VERZET_ENABLED=true|false (default false)
PETITION_VARIANT_CIVIELE_PROCEDURE_ENABLED=true|false (default false)
PETITION_VARIANT_HERZIENING_BOB_ENABLED=true|false (default true)
```

All feature flags are documented in the `config/app.php` file features array.

## License

The source code is released under the [EUPL license](./LICENSES/EUPL-1.2.txt).
The documentation is released under the [CC0 license](./LICENSES/CC0-1.0.txt).
The EUPL 1.2 and the CC0 do not apply to photos, videos, infographics, fonts or other forms of media.

This repository follows the [REUSE Specfication v3.3](https://reuse.software/spec/).
Please see [REUSE.toml](./REUSE.toml) and the individual `*.license` files for copyright and license information.
