<?php

namespace App\Console\Commands;

use App\Services\Plugin\PluginManager;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use App\Models\User;
use App\Utils\Helper;
use Dotenv\Dotenv;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Throwable;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\text;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use App\Models\Plugin;
use Illuminate\Support\Str;

class XboardInstall extends Command
{
    private const USERNAME = '/\A[A-Za-z0-9][A-Za-z0-9_.-]{2,63}\z/';

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'xboard:install';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'xboard 初始化安装';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle(): int
    {
        try {
            $isDocker = file_exists('/.dockerenv');
            $enableSqlite = filter_var(getenv('ENABLE_SQLITE'), FILTER_VALIDATE_BOOLEAN);
            $enableRedis = filter_var(getenv('ENABLE_REDIS'), FILTER_VALIDATE_BOOLEAN);
            $adminAccount = getenv('ADMIN_ACCOUNT', false);
            $this->info("__    __ ____                      _  ");
            $this->info("\ \  / /| __ )  ___   __ _ _ __ __| | ");
            $this->info(" \ \/ / | __ \ / _ \ / _` | '__/ _` | ");
            $this->info(" / /\ \ | |_) | (_) | (_| | | | (_| | ");
            $this->info("/_/  \_\|____/ \___/ \__,_|_|  \__,_| ");
            $envPath = app()->environmentFilePath();
            if (is_link($envPath) || is_dir($envPath)) {
                $this->error('环境配置必须是部署账号可写的普通文件。');
                return self::FAILURE;
            }
            if ($this->getEnvValue('INSTALLED')) {
                $this->warn('面板已安装。请保留现有环境文件和 APP_KEY，并使用升级命令。');
                return self::FAILURE;
            }
            // 选择数据库类型
            $dbType = $enableSqlite ? 'sqlite' : select(
                label: '请选择数据库类型',
                options: [
                    'sqlite' => 'SQLite (无需额外安装)',
                    'mysql' => 'MySQL',
                    'postgresql' => 'PostgreSQL'
                ],
                default: 'sqlite'
            );

            // 使用 match 表达式配置数据库
            $envConfig = match ($dbType) {
                'sqlite' => $this->configureSqlite(),
                'mysql' => $this->configureMysql(),
                'postgresql' => $this->configurePostgresql(),
                default => throw new \InvalidArgumentException("不支持的数据库类型: {$dbType}")
            };

            if (is_null($envConfig)) {
                return self::FAILURE;
            }
            $envConfig['APP_KEY'] = $this->getEnvValue('APP_KEY')
                ?: 'base64:' . base64_encode(Encrypter::generateKey('AES-256-CBC'));
            $isReidsValid = false;
            while (!$isReidsValid) {
                // 判断是否为Docker环境
                if ($isDocker && ($enableRedis || confirm(label: '是否启用Docker内置的Redis', default: true, yes: '启用', no: '不启用'))) {
                    $envConfig['REDIS_HOST'] = '/data/redis.sock';
                    $envConfig['REDIS_PORT'] = 0;
                    $envConfig['REDIS_PASSWORD'] = null;
                } else {
                    $envConfig['REDIS_HOST'] = text(label: '请输入Redis地址', default: '127.0.0.1', required: true);
                    $envConfig['REDIS_PORT'] = text(label: '请输入Redis端口', default: '6379', required: true);
                    $envConfig['REDIS_PASSWORD'] = password(label: '输入 Redis 密码，可留空');
                }
                $redisConfig = [
                    'client' => 'phpredis',
                    'default' => [
                        'host' => $envConfig['REDIS_HOST'],
                        'password' => $envConfig['REDIS_PASSWORD'],
                        'port' => $envConfig['REDIS_PORT'],
                        'database' => 0,
                    ],
                ];
                try {
                    $redis = new \Illuminate\Redis\RedisManager(app(), 'phpredis', $redisConfig);
                    $redis->ping();
                    $isReidsValid = true;
                } catch (\Exception $e) {
                    // 连接失败，输出错误消息
                    $this->error('无法验证 Redis 连接，请核对地址、TLS 和认证配置。');
                    $this->info("请重新输入REDIS配置");
                    $enableRedis = false;
                    sleep(1);
                }
            }

            $account = is_string($adminAccount) && $adminAccount !== '' ? trim($adminAccount) : trim(text(
                label: '请输入管理员用户名',
                required: true,
                validate: fn (string $value): ?string => preg_match(self::USERNAME, trim($value))
                    ? null : '用户名须为 3–64 个字母、数字、点、下划线或连字符，以字母或数字开头。'
            ));
            $email = filter_var($account, FILTER_VALIDATE_EMAIL) ? $account : null;
            if ($email === null && !preg_match(self::USERNAME, $account)) {
                $this->error('管理员用户名无效。');
                return self::FAILURE;
            }
            $username = $email === null ? strtolower($account) : null;
            $password = password(
                label: '设置初始管理员密码',
                required: true,
                validate: fn (string $value): ?string => strlen($value) >= 12 && strlen($value) <= 128
                    && preg_match('/[a-z]/', $value) && preg_match('/[A-Z]/', $value)
                    && preg_match('/[0-9]/', $value) && preg_match('/[^A-Za-z0-9\s]/', $value)
                        ? null : '请输入 12–128 字节，包含大小写字母、数字和标点的密码。'
            );

            $this->saveToEnv($envConfig);
            Config::set('app.key', $envConfig['APP_KEY']);
            foreach (['default', 'cache'] as $connection) {
                Config::set("database.redis.{$connection}.host", $envConfig['REDIS_HOST']);
                Config::set("database.redis.{$connection}.port", $envConfig['REDIS_PORT']);
                Config::set("database.redis.{$connection}.password", $envConfig['REDIS_PASSWORD']);
            }

            $oldMask = umask(0077);
            try {
                if ($this->callSilent('config:cache') !== self::SUCCESS) {
                    throw new \RuntimeException('Could not cache configuration');
                }
            } finally {
                umask($oldMask);
            }
            $this->info('正在导入数据库，请稍等。');
            if ($this->callSilent('migrate', ['--force' => true]) !== self::SUCCESS) {
                $this->error('迁移未完成。保留配置和密钥，核对数据库后恢复。');
                return self::FAILURE;
            }
            $this->info('数据库导入完成');
            $this->info('开始注册管理员账号');
            if (!self::registerAdmin($email, $password, $username)) {
                abort(500, '管理员账号注册失败，请重试');
            }
            self::restoreProtectedPlugins($this);
            $this->info('正在安装默认插件...');
            PluginManager::installDefaultPlugins();
            $this->info('默认插件安装完成');

            $this->info('🎉：一切就绪');
            $this->info("管理员登录名：{$account}");

            $this->info('部署网站后，从 /admin/ 登录管理中心。');
            $this->saveToEnv(['INSTALLED' => true]);
            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('安装未完成。保留当前 APP_KEY 和数据库，按部署说明恢复。');
            return self::FAILURE;
        }
    }

    public static function registerAdmin(?string $email, #[\SensitiveParameter] string $password, ?string $username = null): bool
    {
        $user = new User();
        $user->email = $email;
        if ($username !== null) {
            $user->username = $username;
        }
        $user->password = Hash::driver('argon2id')->make($password);
        $user->uuid = Helper::guid(true);
        $user->token = bin2hex(random_bytes(16));
        $user->is_admin = 1;
        return $user->save();
    }

    private function saveToEnv(#[\SensitiveParameter] array $data): void
    {
        $path = app()->environmentFilePath();
        $oldMask = umask(0077);
        try {
            $handle = fopen($path, 'c+b');
            if ($handle === false) {
                throw new \RuntimeException('Cannot open environment file');
            }
            try {
                if (!flock($handle, LOCK_EX) || !chmod($path, 0600)) {
                    throw new \RuntimeException('Cannot secure environment file');
                }
                $contents = stream_get_contents($handle);
                if ($contents === false) {
                    throw new \RuntimeException('Cannot read environment file');
                }
                if (trim($contents) === '') {
                    $contents = File::get(base_path('.env.example'));
                }
                foreach ($data as $key => $value) {
                    $encoded = match ($value) {
                        true => 'true',
                        false => 'false',
                        null => 'null',
                        default => '"' . addcslashes((string) $value, '\"$') . '"',
                    };
                    $line = $key . '=' . $encoded;
                    if (is_string($value) && (preg_match('/[\x00-\x1f\x7f]/', $value)
                        || (Dotenv::parse($line)[$key] ?? null) !== $value)) {
                        throw new \RuntimeException('Invalid environment value');
                    }
                    $pattern = '/^[ \t]*(?:export[ \t]+)?' . preg_quote($key, '/') . '[ \t]*=[^\r\n]*/m';
                    $contents = preg_replace_callback($pattern, static fn (): string => $line, $contents, -1, $count);
                    if ($count === 0) {
                        $contents .= "\n" . $line . "\n";
                    }
                }
                if (!rewind($handle) || fwrite($handle, $contents) !== strlen($contents)
                    || !ftruncate($handle, strlen($contents)) || !fflush($handle) || !fsync($handle)) {
                    throw new \RuntimeException('Cannot persist environment file');
                }
            } finally {
                fclose($handle);
            }
        } finally {
            umask($oldMask);
        }
    }

    private function getEnvValue(string $key): mixed
    {
        Dotenv::createImmutable(app()->environmentPath(), app()->environmentFile())->safeLoad();
        return Env::get($key);
    }

    /**
     * 配置 SQLite 数据库
     *
     * @return array|null
     */
    private function configureSqlite(): ?array
    {
        $legacyPath = base_path('.docker/.data/database.sqlite');
        $sqliteFile = file_exists($legacyPath) ? $legacyPath : storage_path('database.sqlite');
        if (is_link($sqliteFile) || (file_exists($sqliteFile) && !is_file($sqliteFile))) {
            $this->error('SQLite 数据库必须是普通文件。');
            return null;
        }
        if (!file_exists($sqliteFile)) {
            // 创建空文件
            $oldMask = umask(0077);
            try {
                if (!touch($sqliteFile)) {
                    return null;
                }
            } finally {
                umask($oldMask);
            }
        }

        $envConfig = [
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $sqliteFile,
            'DB_HOST' => '',
            'DB_USERNAME' => '',
            'DB_PASSWORD' => '',
        ];

        try {
            Config::set("database.default", 'sqlite');
            Config::set("database.connections.sqlite.database", $sqliteFile);
            DB::purge('sqlite');
            DB::connection('sqlite')->getPdo();

            if (!blank(DB::connection('sqlite')->getPdo()->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(\PDO::FETCH_COLUMN))) {
                $this->error('SQLite 数据库已有表。请使用升级流程或选择独立的空数据库。');
                return null;
            }
        } catch (\Exception $e) {
            $this->error('无法验证 SQLite 连接，请检查数据库配置。');
            return null;
        }

        return $envConfig;
    }

    /**
     * 配置 MySQL 数据库
     *
     * @return array
     */
    private function configureMysql(): array
    {
        while (true) {
            $envConfig = [
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => text(label: "请输入MySQL数据库地址", default: '127.0.0.1', required: true),
                'DB_PORT' => text(label: '请输入MySQL数据库端口', default: '3306', required: true),
                'DB_DATABASE' => text(label: '请输入MySQL数据库名', default: 'xboard', required: true),
                'DB_USERNAME' => text(label: '请输入MySQL数据库用户名', default: 'xboard', required: true),
                'DB_PASSWORD' => password(label: '请输入 MySQL 数据库密码'),
            ];

            try {
                Config::set("database.default", 'mysql');
                Config::set("database.connections.mysql.host", $envConfig['DB_HOST']);
                Config::set("database.connections.mysql.port", $envConfig['DB_PORT']);
                Config::set("database.connections.mysql.database", $envConfig['DB_DATABASE']);
                Config::set("database.connections.mysql.username", $envConfig['DB_USERNAME']);
                Config::set("database.connections.mysql.password", $envConfig['DB_PASSWORD']);
                DB::purge('mysql');
                DB::connection('mysql')->getPdo();

                if (!blank(DB::connection('mysql')->select('SHOW TABLES'))) {
                    $this->warn('数据库已有表。请选择独立的空数据库，已有面板请使用升级流程。');
                    continue;
                }

                return $envConfig;
            } catch (\Exception $e) {
                $this->error('无法验证 MySQL 连接，请检查数据库配置。');
                $this->info("请重新输入MySQL数据库配置");
            }
        }
    }

    /**
     * 配置 PostgreSQL 数据库
     *
     * @return array
     */
    private function configurePostgresql(): array
    {
        while (true) {
            $envConfig = [
                'DB_CONNECTION' => 'pgsql',
                'DB_HOST' => text(label: "请输入PostgreSQL数据库地址", default: '127.0.0.1', required: true),
                'DB_PORT' => text(label: '请输入PostgreSQL数据库端口', default: '5432', required: true),
                'DB_DATABASE' => text(label: '请输入PostgreSQL数据库名', default: 'xboard', required: true),
                'DB_USERNAME' => text(label: '请输入PostgreSQL数据库用户名', default: 'xboard', required: true),
                'DB_PASSWORD' => password(label: '请输入 PostgreSQL 数据库密码'),
            ];

            try {
                Config::set("database.default", 'pgsql');
                Config::set("database.connections.pgsql.host", $envConfig['DB_HOST']);
                Config::set("database.connections.pgsql.port", $envConfig['DB_PORT']);
                Config::set("database.connections.pgsql.database", $envConfig['DB_DATABASE']);
                Config::set("database.connections.pgsql.username", $envConfig['DB_USERNAME']);
                Config::set("database.connections.pgsql.password", $envConfig['DB_PASSWORD']);
                DB::purge('pgsql');
                DB::connection('pgsql')->getPdo();

                // 检查PostgreSQL数据库是否有表
                $tables = DB::connection('pgsql')->select("SELECT tablename FROM pg_tables WHERE schemaname = 'public'");
                if (!blank($tables)) {
                    $this->warn('数据库已有表。请选择独立的空数据库，已有面板请使用升级流程。');
                    continue;
                }

                return $envConfig;
            } catch (\Exception $e) {
                $this->error('无法验证 PostgreSQL 连接，请检查数据库配置。');
                $this->info("请重新输入PostgreSQL数据库配置");
            }
        }
    }

    /**
     * 还原内置受保护插件（可在安装和更新时调用）
     * Docker 部署时 plugins/ 目录被外部挂载覆盖，需要从镜像备份中还原默认插件
     */
    public static function restoreProtectedPlugins(?Command $console = null)
    {
        $backupBase = '/opt/default-plugins';
        $pluginsBase = base_path('plugins');

        if (!File::isDirectory($backupBase)) {
            $console?->info('非 Docker 环境或备份目录不存在，跳过插件还原。');
            return;
        }

        foreach (Plugin::PROTECTED_PLUGINS as $pluginCode) {
            $dirName = Str::studly($pluginCode);
            $source = "{$backupBase}/{$dirName}";
            $target = "{$pluginsBase}/{$dirName}";

            if (!File::isDirectory($source)) {
                continue;
            }

            if (File::exists($target) || is_link($target)) {
                continue;
            }
            $staging = $pluginsBase . '/.install-' . Str::random(20);
            try {
                if (!File::copyDirectory($source, $staging) || !rename($staging, $target)) {
                    throw new \RuntimeException('Could not restore bundled plugin: ' . $dirName);
                }
                $console?->info("已同步缺失的内置插件 [{$dirName}]");
            } finally {
                if (File::isDirectory($staging) && !is_link($staging)) {
                    File::deleteDirectory($staging);
                }
            }
        }
    }
}
