<?php
namespace obray\data;

use obray\core\Helpers;
use obray\data\sql\Index;
use obray\data\sql\SQLForeignKey;
use PDO;
use Reflection;
use ReflectionClass;

class Table
{
    private DBConn $DBConn;
    private string $modelsPath;
    private string $seedsPath;
    private string $dbName;
    private array $featureSet;
    private $tableCreationCount = 0;
    private $tablesCreated = [];
    private $tables = [];
    protected $migrationSummary = [
        'tables_checked' => 0,
        'tables_current' => 0,
        'tables_with_changes' => 0,
        'columns_checked' => 0,
        'columns_missing' => 0,
        'columns_mismatched' => 0,
        'foreign_keys_missing' => 0,
        'indexes_missing' => 0,
        'triggers_checked' => 0,
        'triggers_missing' => 0,
        'seeds_inserted' => 0,
        'seeds_updated' => 0
    ];
    private bool $dryRun = false;
    private bool $quiet = false;
    private bool $verbose = false;
    private bool $skipSeeds = false;
    private bool $seedsOnly = false;
    private bool $assumeYes = false;
    private ?array $tableFilter = null;

    public function __construct(
        DBConn $DBConn,
        ?string $modelsPath = null,
        ?string $seedsPath = null,
        ?string $dbName = null,
        ?array $featureSet = null
    ) {
        $this->DBConn = $DBConn;
        $this->modelsPath = $modelsPath ?? (defined('__BASE_DIR__') ? __BASE_DIR__ . 'src/models' : '');
        $this->seedsPath = $seedsPath ?? (defined('__BASE_DIR__') ? __BASE_DIR__ . 'src/seeds/' : '');
        $this->dbName = $dbName ?? (defined('__BASE_DB_NAME__') ? __BASE_DB_NAME__ : '');
        $this->featureSet = $featureSet ?? (defined('__FEATURE_SET__') ? __FEATURE_SET__ : []);
    }

     /**
     * migrate
     * This creates and seeds all needed tables for a new project.
     * 
     * TODO: Support updates to tables
     * 
     * @param bool $printTable Prints table path to console
     * @param bool $printSQL Prints table create sql to console
     * @param bool $printSeed Prints seed data to console
     * @param bool $dry_run Skip executing SQL and only print it
     * @param bool $quiet Suppress non-essential output (still shows changes/errors/summary)
     * @param bool $verbose Force table/sql/seed output
     * @param string $tables Comma separated list of table names to include (others skipped)
     * @param bool $skip_seeds Skip seeding entirely
     * @param bool $seeds_only Only run seeds, skip schema changes/creation
     * @param bool $assume_yes Execute schema changes without prompting for each change
     * @param bool $yes Alias for assume_yes
     * 
     * @return void
     */
    public function migrate(
        bool $printTable = false,
        bool $printSQL = false,
        bool $printSeeds = false,
        $debug = false,
        bool $dry_run = false,
        bool $quiet = false,
        bool $verbose = false,
        string $tables = '',
        bool $skip_seeds = false,
        bool $seeds_only = false,
        bool $assume_yes = false,
        bool $yes = false
    ) : void
    {
        // normalize flags from CLI query params
        $this->dryRun = filter_var($dry_run, FILTER_VALIDATE_BOOLEAN);
        $this->quiet = filter_var($quiet, FILTER_VALIDATE_BOOLEAN);
        $this->verbose = filter_var($verbose, FILTER_VALIDATE_BOOLEAN);
        $this->skipSeeds = filter_var($skip_seeds, FILTER_VALIDATE_BOOLEAN);
        $this->seedsOnly = filter_var($seeds_only, FILTER_VALIDATE_BOOLEAN);
        $this->assumeYes = filter_var($assume_yes, FILTER_VALIDATE_BOOLEAN) || filter_var($yes, FILTER_VALIDATE_BOOLEAN);
        if(!empty($tables)){
            $this->tableFilter = array_map('strtolower', array_map('trim', explode(',', $tables)));
        }
        if($this->quiet && !$this->verbose){
            $printTable = false;
            $printSQL = false;
            $printSeeds = false;
        }
        if($this->verbose){
            $printTable = true;
            $printSQL = true;
            $printSeeds = true;
        }

        // get a list of existing tables
        $stmt = $this->DBConn->query("SELECT * 
                                FROM INFORMATION_SCHEMA.TABLES 
                               WHERE TABLE_SCHEMA = '" . $this->dbName . "';"
        );
        $this->tables = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $this->tables[] = $row['TABLE_NAME'];
        }

        // Create and seed all tables from models folder in bm project.
        $this->createTablesFromModelsFolder('/', $printTable, $printSQL, $printSeeds);

        // Manually create Tables that live in obray/src/users/
        if(!$this->quiet){
            Helpers::console("%s", "**** Tables from core ****" . "\n", "RedBackground");
        }
        $this->create('obray\users\RolePermission', $printTable, $printSQL, $printSeeds);
        $this->create('obray\users\Role', $printTable, $printSQL, $printSeeds);
        $this->create('obray\users\UserRole', $printTable, $printSQL, $printSeeds);
        $this->create('obray\users\UserPermission', $printTable, $printSQL, $printSeeds);

        // Deprecated warning removed

        if(!$this->quiet){
            Helpers::console("%s","\n ********* Tables Created (" . $this->tableCreationCount . ") **********\n", "GreenBold");
            if(empty($this->tablesCreated)){
                Helpers::console("%s","\n\t No tables created\n\n", "GreenBold");
            }
            sort($this->tablesCreated);
            forEach($this->tablesCreated as $createdTable){
                Helpers::console("%s","\t $createdTable\n", "GreenBold");
            }
        }

        // Print concise summary
        Helpers::console("%s", "\nMigration Summary\n\n", "GreenBold");
        Helpers::console(
            "%s",
            sprintf(
                "\tTables: %d checked | %d current | %d with changes\n",
                $this->migrationSummary['tables_checked'],
                $this->migrationSummary['tables_current'],
                $this->migrationSummary['tables_with_changes']
            )
        );
        Helpers::console(
            "%s",
            sprintf(
                "\tColumns: %d checked | %d missing | %d mismatched\n",
                $this->migrationSummary['columns_checked'],
                $this->migrationSummary['columns_missing'],
                $this->migrationSummary['columns_mismatched']
            )
        );
        Helpers::console(
            "%s",
            sprintf("\tForeign keys missing: %d\n", $this->migrationSummary['foreign_keys_missing'])
        );
        Helpers::console(
            "%s",
            sprintf("\tIndexes missing: %d\n", $this->migrationSummary['indexes_missing'])
        );
        Helpers::console("%s", sprintf("\tTriggers: %d checked | %d missing\n",
            $this->migrationSummary['triggers_checked'], $this->migrationSummary['triggers_missing']));
        Helpers::console(
            "%s",
            sprintf("\tSeeds applied: %d inserts | %d updates\n\n", $this->migrationSummary['seeds_inserted'], $this->migrationSummary['seeds_updated'])
        );
    }

     /**
     * createTablesFromModelsFolder
     * This method traverses the models folder recusively in the bm project and creates tables for any classes that extend the DBO Class.
     * It compares against the Feature Set that has been configured for the project.
     * 
     * @param string $path
     * @param bool $printTable Prints table path to console
     * @param bool $printSQL Prints table create sql to console
     * @param bool $printSeed Prints seed data to console
     * 
     * @return void
     */
    private function createTablesFromModelsFolder(string $path = '/', bool $printTable = true, bool $printSQL = true, bool $printSeeds = true) : void
    {
        $files = scandir($this->modelsPath . $path);
        forEach($files as $i => $file){
            if($i < 2) continue;
            if(is_dir($this->modelsPath . $path . $file)){
                $this->createTablesFromModelsFolder( $path . $file . '/', $printTable, $printSQL, $printSeeds);
            } else {
                $modelPath = str_replace('/', '\\', $path);
                $classStr = "\models" . $modelPath . str_replace('.php', '', $file);
                // Check if it is a DBO class
                if(is_subclass_of($classStr, 'obray\data\DBO')){
                    $reflectionClass = new ReflectionClass($classStr);
                    $ClassFeatureSet = $reflectionClass->getConstant('FEATURE_SET');
                    if(empty($ClassFeatureSet)) continue;
                    
                    // Check against Feature Set
                    if(!empty(array_intersect($this->featureSet, $ClassFeatureSet))){
                        // Helpers::console("%s", $classStr . "\n", "GreenBold");
                        $this->create($classStr, $printTable, $printSQL, $printSeeds);
                    }
                } 
            }
        }
    }

    /**
     * create
     * This creates and seeds a table for the given class that is provided.
     * 
     * @param string $class
     * @param bool $printTable Prints table path to console
     * @param bool $printSQL Prints table create sql to console
     * @param bool $printSeed Prints seed data to console
     * 
     * @return void
     */
    public function create(string $class, bool $printTable = true, bool $printSQL = true, bool $printSeeds = true) : void
    {
        $table = self::getTable($class);
        if($this->tableFilter !== null && !in_array(strtolower($table), $this->tableFilter)) return;

        $columns = self::getColumns($class);

        if($this->seedsOnly){
            if(in_array($class::TABLE, $this->tables) && !$this->skipSeeds && !$this->dryRun){
                if(defined($class . '::KEEP_SEEDS_CURRENT') && defined($class . '::SEED_FILE')){
                    $this->seedFile($class, $printSeeds);
                }
        
                if(defined($class . '::KEEP_SEEDS_CURRENT') && defined($class . '::SEED_CONSTANTS')){
                    $this->seedConstants($class, $columns, $printSeeds);
                }
            }
            return;
        }

        // Preflight every declared trigger before changing this table. Conflicts
        // must not leave a partially installed set of history protections.
        $triggerPlan = (new ModelTriggers($this->DBConn))->plan($class);
        $this->migrationSummary['triggers_checked'] += count(defined($class . '::TRIGGERS') ? $class::TRIGGERS : []);
        $this->migrationSummary['triggers_missing'] += count($triggerPlan);
        if(!$this->dryRun) $this->disableConstraints();
        try {

        $reflection = new \ReflectionClass($class);
        $properties = $reflection->getProperties();

        $keys = [];
        $constraints = [];

        $columnSQL = [];

        if(in_array($class::TABLE, $this->tables)){

            $currentBefore = $this->migrationSummary['tables_current'];
            $this->updateTable($class::TABLE, $class);
            if ($triggerPlan !== [] && $this->migrationSummary['tables_current'] > $currentBefore) {
                $this->migrationSummary['tables_current']--;
                $this->migrationSummary['tables_with_changes']++;
            }
            
            if(!$this->skipSeeds && !$this->dryRun && defined($class . '::KEEP_SEEDS_CURRENT') && defined($class . '::SEED_FILE')){
                $this->seedFile($class, $printSeeds);
            }
    
            if(!$this->skipSeeds && !$this->dryRun && defined($class . '::KEEP_SEEDS_CURRENT') && defined($class . '::SEED_CONSTANTS')){
                $this->seedConstants($class, $columns, $printSeeds);
            }

            $this->applyTriggerPlan($triggerPlan, $this->dryRun, $this->assumeYes);
            return;
        }

        $sql = "\nCREATE TABLE `" . $table . '`' . "(\n";
        $this->tableCreationCount++;
        array_push($this->tablesCreated, $table);

        if ($printTable) Helpers::console("%s","*** Scripting Table " . $table . " ***\n","GreenBold");

        forEach($columns as $column){
            if(strpos($column->propertyClass, 'PrimaryKey')) $primaryKey = $column->propertyName;
            $columnSQL[] = "\t" . ($column->propertyClass)::createSQL($column->propertyName);
        }
        $sql .= implode(",\n", $columnSQL);

        // build indexes
        if(defined($class . '::INDEXES')){
            forEach($class::INDEXES as $index){
                $normalizedIndex = Index::normalize($index);
                $keys[] = Index::createSQL($normalizedIndex['columns'], $normalizedIndex['type'], $normalizedIndex['name']);
            }
        }
        
        // build Foreign Keys
        if(defined($class . '::FOREIGN_KEYS')){
            forEach($class::FOREIGN_KEYS as $key){
                $foreign = SQLForeignKey::createSQL(...$key);
                $keys[] = $foreign[0];
                $constraints[] = $foreign[1];
            }
        }
        
        if(!empty($primaryKey)){
            $sql .= ",\n\n\tPRIMARY KEY (`" . $primaryKey . "`)";
        }
        if(!empty($keys)){
            $sql .= ",\n\t";
            $sql .= implode(",\n\t", $keys);
        }
        if(!empty($constraints)){
            $sql .= ",\n\t";
            $sql .= implode(",\n\t", $constraints);
        }

        $sql .= "\n".') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;' . "\n\n";

        if($printSQL || $this->dryRun) Helpers::console("%s","\n" . $sql . "\n","Blue");

        if($this->dryRun){
            Helpers::console("%s", "[DRY RUN] Skipping CREATE TABLE execution for {$table}\n", "Yellow");
        } else {
            $this->DBConn->query($sql);
        }

        if(!$this->skipSeeds && !$this->dryRun && defined($class . '::SEED_FILE')){
            $this->seedFile($class, $printSeeds);
        }

        if(!$this->skipSeeds && !$this->dryRun && defined($class . '::SEED_CONSTANTS')){
            $this->seedConstants($class, $columns, $printSeeds);
        }

        // Direct create already authorizes creating this new table and its schema.
        $this->applyTriggerPlan($triggerPlan, $this->dryRun, true);
        } finally {
            if(!$this->dryRun) $this->enableConstraints();
        }
    }

    /** Targeted trigger repair using the same model contract as create/migrate. */
    public function migrateTriggers(string $class, bool $dry_run = true, bool $assume_yes = false): array
    {
        $plan = (new ModelTriggers($this->DBConn))->plan($class);
        $this->applyTriggerPlan($plan, $dry_run, $assume_yes);
        return $plan;
    }

    private function applyTriggerPlan(array $plan, bool $dryRun, bool $assumeYes): void
    {
        foreach ($plan as $sql) {
            Helpers::console("%s", "\n{$sql}\n", "Blue");
        }
        if ($plan === []) return;
        if ($dryRun) {
            Helpers::console("%s", "[DRY RUN] No triggers installed.\n", "Yellow");
            return;
        }
        if (!$assumeYes && !$this->confirmSchemaChange()) {
            throw new \RuntimeException('Trigger migration cancelled; required schema protections are not installed.');
        }
        // DDL errors must propagate. Never report a protected schema after failure.
        foreach ($plan as $sql) $this->DBConn->run($sql);
    }

    protected function updateTable($table, $class)
    {
        $this->migrationSummary['tables_checked']++;
        //print_r($class . "\n");
        $classCols = $this->getColumns($class);
        
        $stmt = $this->DBConn->query("SHOW CREATE TABLE $table;");
        $create = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {

            //print_r($row["Create Table"]);
            
            // Use regex to capture column details
            //$pattern = '/\s*`(\w+)`\s+(\w+)(?:\((\d+)(?:,\s*(\d+))?\))?\s*(unsigned)?\s*(NOT NULL)?\s*(AUTO_INCREMENT)?\s*(DEFAULT\s*(?:NULL|CURRENT_TIMESTAMP|\'[^\']*\'))?(?:\s*ON UPDATE CURRENT_TIMESTAMP)?,?/i';
            //$pattern = '/\s*`(\w+)`\s+(\w+)(?:\((\d+)(?:,\s*(\d+))?\))?\s*(unsigned)?\s*(?:COLLATE\s+\w+)?\s*(NOT NULL)?\s*(AUTO_INCREMENT)?\s*(DEFAULT\s*(?:NULL|CURRENT_TIMESTAMP|\'[^\']*\'))?(?:\s*ON UPDATE CURRENT_TIMESTAMP)?,?/i';
            $pattern = '/^\s*`(\w+)`\s+(\w+)(?:\((\d+)(?:,\s*(\d+))?\))?\s*(unsigned)?\s*(?:CHARACTER SET\s+\w+)?\s*(?:COLLATE\s+\w+)?\s*(NOT NULL)?\s*(AUTO_INCREMENT)?\s*(DEFAULT\s*(?:NULL|CURRENT_TIMESTAMP|\'[^\']*\'))?(?:\s*ON UPDATE CURRENT_TIMESTAMP)?,?/im';

            $primaryKeyPattern = '/PRIMARY KEY \(`([^`]+)`\)/';

            preg_match_all($pattern, $row["Create Table"], $matches, PREG_SET_ORDER);
            preg_match($primaryKeyPattern, $row["Create Table"], $primaryKeyMatch);

            $primaryKey = isset($primaryKeyMatch[1]) ? $primaryKeyMatch[1] : null;

            $columns = [];
            foreach ($matches as $match) {
                if (!empty($match[2]) && $match[2] == 'FOREIGN') continue;
                $column = [
                    'raw' => $match[0],
                    'name' => $match[1],
                    'type' => $match[2],
                    'length' => !empty($match[3]) ? $match[3] : ($match[2] == 'int' ? 11 : null),
                    'precision' => ($match[2] == 'decimal' && !empty($match[4])) ? $match[4] : null,
                    'unsigned' => !empty($match[5]) ? true : false,
                    'not_null' => !empty($match[6]) ? true : false,
                    'auto_increment' => !empty($match[7]) ? true : false,
                    'default' => !empty($match[8]) ? $match[8] : null,
                    'on_update' => strpos($match[0], 'ON UPDATE CURRENT_TIMESTAMP') !== false ? 'CURRENT_TIMESTAMP' : null,
                    'is_primary' => $match[1] === $primaryKey, // Mark if this column is the primary key
                ];
                $columns[] = $column;
            }

            $newCols = $classCols;
            foreach ($classCols as $index => $classCol) {
                foreach ($columns as $column) {
                    if ($classCol->name == 'col_' . $column['name']) {
                        unset($newCols[$index]);
                    }
                }
            }

            $this->migrationSummary['columns_checked'] += count($columns);
            $tableChanges = 0;

            if(!empty($newCols)){
                forEach($newCols as $newCol){

                    Helpers::console("%s", "\nTable ");
                    Helpers::console("%s", $table, "YellowBold");
                    Helpers::console("%s", " is missing column ");
                    Helpers::console("%s", str_replace('col_', '', $newCol->name) . ": \n\n", "YellowBold");
                    
                    $this->migrationSummary['columns_missing']++;
                    $tableChanges++;
                    $this->addColumn($table, ($newCol->propertyClass)::createSQL(str_replace('col_', '', $newCol->name)));
                }
            }
            
            forEach($columns as $column){
                
                $type = $this->getType($column);
                
                $isColumnFound = false; $selectedClassCol = null;
                forEach($classCols as $classCol){

                    if($classCol->propertyClass == 'obray\data\types\ForeignKeyNullable') $classCol->propertyClass = 'obray\data\types\Int11UnsignedNullable';
                    if($classCol->propertyClass == 'obray\data\types\ForeignKey') $classCol->propertyClass = 'obray\data\types\Int11Unsigned';
                    if($classCol->propertyClass == 'obray\data\types\Password') $classCol->propertyClass = 'obray\data\types\Varchar255Nullable';
                    if($classCol->name == 'col_' . $column['name']) {
                        
                        $selectedClassCol = $classCol;
                        $isColumnFound = true;
                        break;
                    }         
                }
                
                if(
                    $selectedClassCol
                    && $isColumnFound
                    && 'obray\\data\\types\\' . $type != $selectedClassCol->propertyClass
                    && !$this->columnSqlDefinitionsMatch($type, $selectedClassCol->propertyClass, str_replace('col_', '', $selectedClassCol->name))
                    && !$this->unsignedDecimalZeroDefaultMatches($row['Create Table'], $selectedClassCol->propertyClass, $column['name'])
                ) {

                    //print_r(('obray\\data\\types\\' . $type)::createSQL($column['name']) . "\n");
                    //print_r($column);
                    //print_r($selectedClassCol);

                    Helpers::console("%s", "\nOn table ");
                    Helpers::console("%s", $table, "YellowBold");
                    Helpers::console("%s", " on column ");
                    Helpers::console("%s", str_replace('col_', '', $selectedClassCol->name) . ": \n\n", "YellowBold");
                    Helpers::console("%s", "\tCurrent Data Type: ");
                    Helpers::console("%s", 'obray\\data\\types\\' . $type . "\n", "Blue");
                    Helpers::console("%s", "\tDefined Data Type: ");
                    Helpers::console("%s", $selectedClassCol->propertyClass . "\n\n", "Blue");
                    Helpers::console("%s", "\tParsed Column Details -> type: {$column['type']}, length: {$column['length']}, precision: " . ($column['precision'] ?? 'null') . ", unsigned: " . ($column['unsigned'] ? 'true' : 'false') . ", default: " . ($column['default'] ?? 'null') . "\n\n", "PurpleMuted");

                    $this->migrationSummary['columns_mismatched']++;
                    $tableChanges++;
                    $this->alterTable($table, ($selectedClassCol->propertyClass)::createSQL(str_replace('col_', '', $selectedClassCol->name)));
                };
                
                //$columns[] = $column;
            }

            $pattern = '/CONSTRAINT\s+`([^`]+)`\s+FOREIGN KEY\s+\(`([^`]+)`\)\s+REFERENCES\s+`([^`]+)`\s+\(`([^`]+)`\)(?:\s+ON DELETE\s+(CASCADE|SET NULL|RESTRICT|NO ACTION))?(?:\s+ON UPDATE\s+(CASCADE|SET NULL|RESTRICT|NO ACTION))?/';

            preg_match_all($pattern, $row["Create Table"], $matches, PREG_SET_ORDER);

            $foreignKeys = [];
            foreach ($matches as $match) {
                $foreignKeys[] = [
                    'constraint_name' => $match[1],
                    'column_name' => $match[2],
                    'referenced_table' => $match[3],
                    'referenced_column' => $match[4],
                    'on_delete' => $match[5] ?? null,
                    'on_update' => $match[6] ?? null,
                ];
            }

            // build Foreign Keys

            if(defined($class . '::FOREIGN_KEYS')){
                $newForeignKeys = $class::FOREIGN_KEYS;
                forEach($class::FOREIGN_KEYS as $index => $key){
                    forEach($foreignKeys as $foreignKey){
                        if($foreignKey['column_name'] == $key[0] && $foreignKey['referenced_table'] == $key[1] && $foreignKey['referenced_column'] == $key[2]){
                            unset($newForeignKeys[$index]);
                        }
                    }
                }
            }

            if(!empty($newForeignKeys)) {

                foreach($newForeignKeys as $newForeignKey){

                    Helpers::console("%s", "\nTable ");
                    Helpers::console("%s", $table, "YellowBold");
                    Helpers::console("%s", " is missing a foreign key to ");
                    helpers::console("%s", $newForeignKey[1], "YellowBold");
                    Helpers::console("%s", " on ");
                    helpers::console("%s", $newForeignKey[0], "YellowBold");
                    helpers::console("%s", ' -> ');
                    helpers::console("%s", $newForeignKey[2] . "\n\n", "YellowBold");

                    $foreign = SQLForeignKey::createSQL(...$newForeignKey);
                    $this->migrationSummary['foreign_keys_missing']++;
                    $tableChanges++;
                    $this->addForeignKey($table, $foreign[1]);
                }
            }

            // Parse existing indexes from SHOW CREATE TABLE (excludes PRIMARY KEY and FOREIGN KEY constraints)
            $indexPattern = '/^\s*(UNIQUE\s+)?KEY\s+`([^`]+)`\s+\(([^)]+)\)/im';
            preg_match_all($indexPattern, $row["Create Table"], $indexMatches, PREG_SET_ORDER);

            $existingIndexes = [];
            foreach ($indexMatches as $match) {
                $cols = array_map(fn($c) => trim($c, '` '), explode(',', $match[3]));
                $existingIndexes[] = [
                    'columns' => $cols,
                    'type'    => !empty(trim($match[1])) ? 'UNIQUE' : '',
                ];
            }

            // Find indexes defined in the model that are missing from the DB
            if(defined($class . '::INDEXES')){
                foreach($class::INDEXES as $entry){
                    $normalized = \obray\data\sql\Index::normalize($entry);
                    $found = false;
                    foreach($existingIndexes as $existing){
                        if($existing['type'] === $normalized['type'] && empty(array_diff($normalized['columns'], $existing['columns'])) && empty(array_diff($existing['columns'], $normalized['columns']))){
                            $found = true;
                            break;
                        }
                    }
                    if(!$found){
                        Helpers::console("%s", "\nTable ");
                        Helpers::console("%s", $table, "YellowBold");
                        Helpers::console("%s", " is missing index on ");
                        Helpers::console("%s", implode(', ', $normalized['columns']) . ($normalized['type'] === 'UNIQUE' ? ' (UNIQUE)' : '') . "\n\n", "YellowBold");
                        $this->migrationSummary['indexes_missing']++;
                        $tableChanges++;
                        $this->addIndex($table, \obray\data\sql\Index::createSQL($normalized['columns'], $normalized['type'], $normalized['name'] ?? null));
                    }
                }
            }

            if($tableChanges === 0){
                $this->migrationSummary['tables_current']++;
            } else {
                $this->migrationSummary['tables_with_changes']++;
            }
        }


    }

    protected function addColumn($table, $sql)
    {
        $alterSql = "ALTER TABLE $table ADD COLUMN $sql;";

        Helpers::console("%s", "*** SQL TO EXECUTE START ***\n\n", "WhiteBold");
        Helpers::console("%s", "\t" . $alterSql . "\n\n");
        Helpers::console("%s", "*** SQL TO EXECUTE END ***\n\n\n", "WhiteBold");
        $this->executeSchemaSql($alterSql);
    }

    protected function addForeignKey($table, $sql = '')
    {
        $alterSql = "ALTER TABLE $table ADD $sql;";
        Helpers::console("%s", "*** SQL TO EXECUTE START ***\n\n", "WhiteBold");
        Helpers::console("%s", "\t" . $alterSql . "\n\n");
        Helpers::console("%s", "*** SQL TO EXECUTE END ***\n\n\n", "WhiteBold");
        $this->executeSchemaSql($alterSql);
    }

    protected function addIndex($table, $sql)
    {
        $alterSql = "ALTER TABLE $table ADD $sql;";
        Helpers::console("%s", "*** SQL TO EXECUTE START ***\n\n", "WhiteBold");
        Helpers::console("%s", "\t" . $alterSql . "\n\n");
        Helpers::console("%s", "*** SQL TO EXECUTE END ***\n\n\n", "WhiteBold");
        $this->executeSchemaSql($alterSql);
    }

    protected function alterTable($table, $sql)
    {
        $alterSql = "ALTER TABLE $table MODIFY COLUMN $sql;";
        Helpers::console("%s", "*** SQL TO EXECUTE START ***\n\n", "WhiteBold");
        Helpers::console("%s", "\t" . $alterSql . "\n\n");
        Helpers::console("%s", "*** SQL TO EXECUTE END ***\n\n\n", "WhiteBold");
        $this->executeSchemaSql($alterSql);
    }

    private function executeSchemaSql(string $alterSql): void
    {
        if($this->dryRun){
            Helpers::console("%s", "[DRY RUN] No changes executed.\n\n", "Yellow");
            return;
        }

        if (!$this->confirmSchemaChange()) {
            echo "Operation cancelled.\n";
            return;
        }

        echo "Proceeding with changes...\n";
        try {
            $this->DBConn->run($alterSql);
        } catch (\Throwable $e) {
            Helpers::console("%s", "Error executing SQL:\n", "RedBold");
            Helpers::console("%s", $e->getMessage() . "\n", "Red");
            echo "Continue? (y/n): ";
            $continue = trim(fgets(STDIN));
            if (strtolower($continue) !== 'y') {
                echo "Stopping on error.\n";
                exit(1);
            }
        }
    }

    private function confirmSchemaChange(): bool
    {
        if ($this->assumeYes) {
            Helpers::console("%s", "[ASSUME YES] Executing without per-change prompt.\n", "Yellow");
            return true;
        }

        echo "Are you sure you want to make changes? (y/n): ";
        $userInput = trim(fgets(STDIN));
        return strtolower($userInput) === 'y';
    }

    private function getType($column)
    {
        // Normalize the type so comparisons are consistent and add a fallback for unknown types
        $type = strtolower(trim((string)$column['type']));

        switch($type)
        {
            case 'timestamp':
            case 'datetime':
                if($column['default'] == 'DEFAULT CURRENT_TIMESTAMP') return 'DateTimeCreated';
                if($column['on_update'] == 'CURRENT_TIMESTAMP') return 'DateTimeModified';
                if($column['default'] == 'DEFAULT NULL') return 'DateTimeNullable';
                return 'DateTime';
                break;
            case 'date':
                if($column['default'] == 'DEFAULT NULL') return 'DateNullable';
                return 'Date';
                break;
            case 'varchar':
                if($column['not_null']) return 'Varchar' . $column['length'];
                return 'Varchar' . $column['length'] . 'Nullable';
                break;
            case 'int':
                if($column['is_primary'] == true) return 'PrimaryKey';
                $type = 'Int' . $column['length'];
                if($column['unsigned']) $type .= 'Unsigned';
                if(!$column['not_null']) $type .= 'Nullable';
                if($column['default'] == 'DEFAULT \'1\'') $type .= 'Default1';
                if($column['default'] == 'DEFAULT \'0\'') $type .= 'Default0';
                return $type;
                break;
            case 'tinyint':
                if($column['default'] == 'DEFAULT \'0\'') return 'Boolean';
                return 'BooleanTrue';
            case 'text':
                return 'Text';
            case 'mediumtext':
                return 'MediumText';
        case 'decimal':
            // Prefer the precision captured, but fall back to parsing the raw column definition
            $scale = $column['precision'];
            if($scale === null && !empty($column['raw']) && preg_match('/decimal\\(\\d+,(\\d+)\\)/i', $column['raw'], $matches)){
                $scale = $matches[1];
            }
            if($scale === null && !empty($column['default']) && preg_match('/\\.(\\d+)/', $column['default'], $matches)){
                $scale = strlen($matches[1]);
            }
            $precision = $column['length'];
            if($precision === null && !empty($column['raw']) && preg_match('/decimal\\((\\d+),\\d+\\)/i', $column['raw'], $matches)){
                $precision = $matches[1];
            }

            // Prefer an explicit precision-aware decimal type when one exists in the app/core type registry.
            if ($precision !== null && $scale !== null) {
                $precisionAwareType = 'Decimal' . $precision . '_' . $scale;
                if (!$column['not_null']) {
                    $precisionAwareType .= 'Nullable';
                }
                if (class_exists('obray\\data\\types\\' . $precisionAwareType)) {
                    return $precisionAwareType;
                }
            }

            // Keep legacy decimal mappings (Decimal, Decimal5, Decimal6, etc.) for the common DECIMAL(10, <scale>) case.
            $type = 'Decimal';
            if (!empty($scale) && $scale != 2) {
                $type .= $scale;
            }
            if (!$column['not_null']) $type .= 'Nullable';
            return $type;
            break;
            case 'float':
                // Float types are always unsigned in our definitions; ignore unsigned when mapping back to class
                return $column['not_null'] ? 'Flt' : 'FltNullable';
                break;
            default:
                // Return the raw type string so it can still be surfaced for debugging
                return ucfirst($type);
        }
    }

    private function columnSqlDefinitionsMatch(string $currentType, string $definedTypeClass, string $columnName): bool
    {
        $currentTypeClass = 'obray\\data\\types\\' . $currentType;
        if (!class_exists($currentTypeClass) || !class_exists($definedTypeClass)) {
            return false;
        }

        return $this->normalizeColumnSql($currentTypeClass::createSQL($columnName)) === $this->normalizeColumnSql($definedTypeClass::createSQL($columnName));
    }

    private function unsignedDecimalZeroDefaultMatches(string $createTable, string $definedTypeClass, string $columnName): bool
    {
        // The inferred DECIMAL class loses UNSIGNED. Compare the stored DDL for
        // this definition before proposing a redundant ALTER.
        $column = preg_quote('`' . $columnName . '`', '/');
        $definition = $column . '\s+DECIMAL\((\d+),\s*(\d+)\)\s+UNSIGNED\s+NOT NULL\s+DEFAULT\s+(?:0(?:\.0+)?|\'0(?:\.0+)?\')';
        if (!preg_match('/\A' . $definition . '\s*\z/i', $definedTypeClass::createSQL($columnName), $defined)) {
            return false;
        }
        return preg_match('/^\h*' . $definition . '\h*,?\h*\r?$/im', $createTable, $stored) === 1
            && $stored[1] === $defined[1] && $stored[2] === $defined[2];
    }

    private function normalizeColumnSql(string $sql): string
    {
        return strtolower(trim(preg_replace('/\s+/', ' ', $sql)));
    }

    

    /**
     * getTable
     * This finds the Table name for a given DBO class
     * 
     * @param string $class
     * @return string 
     * @throws Exception
     */
    static public function getTable($class)
    {
        $reflection = new \ReflectionClass($class);
        try {
            $table = $class::TABLE;
        } catch (\Exception $e) {
            throw new \Exception("Class does not have a table property, not compatible with data class.");
        }
        return $table;
    }

    /**
     * getPrimaryKey
     * This finds the primary key for a given DBO class
     * 
     * @param string $class
     * @return string 
     * @throws Exception
     */
    static public function getPrimaryKey(string $class) : string
    {
        $reflection = new \ReflectionClass($class);
        $properties = $reflection->getProperties();
        forEach($properties as $property){
            $propertyType = $property->getType();
            if($propertyType === null) continue;
            $propertyClass = $propertyType->getName();
            if(strpos($propertyClass, 'PrimaryKey') !== false){
                return substr($property->name, 4);
            }
        }
        throw new \Exception("No primary key found.");
    }

    /**
     * getColumns
     * Parses a given class properties and generates an array of column names from those properties
     * Properties are defined with a 'col_' at the beginning of them.
     * 
     * @param string $class
     * @return array $columns
     */
    private static array $columnCache = [];

    static public function getColumns(string $class) : array
    {
        if (isset(self::$columnCache[$class])) {
            return self::$columnCache[$class];
        }

        $reflection = new \ReflectionClass($class);
        $properties = $reflection->getProperties();

        $columns = [];
        forEach($properties as $property){
            $propertyType = $property->getType();
            if($propertyType === null) continue;
            $propertyClass = $propertyType->getName();
            if(strpos($propertyClass, 'obray\\dataTypes\\') === false && strpos($property->name, 'col_') !== 0) continue;

            $columns[] = (object)[
                'name' => $property->name,
                'class' => $property->class,
                'propertyClass' => $propertyClass,
                'propertyName' => substr($property->name, 4)
            ];
        }
        return self::$columnCache[$class] = $columns;
    }

    /**
     * seedFile
     * This seeds a table from a given .csv file found in /src/seeds/ folder
     * 
     * @param string $class
     * @param bool $printSeed Prints seed data to console
     * 
     * @return void
     */
    private function seedFile(string $class, bool $printSeed = true) : void
    {
        $querier = new Querier($this->DBConn);

        $reflectionClass = new ReflectionClass($class);
        $seedInsertOnly = $this->shouldInsertSeedsOnly($reflectionClass);
        $seedPreserveColumns = $this->seedPreserveColumns($reflectionClass);
        $SeedFile = $reflectionClass->getConstant('SEED_FILE');
        $seedMatchColumns = [];
        if ($reflectionClass->hasConstant('SEED_MATCH_COLUMNS')) {
            $candidateColumns = $reflectionClass->getConstant('SEED_MATCH_COLUMNS');
            if (is_array($candidateColumns)) {
                $seedMatchColumns = array_values(array_filter($candidateColumns, static function ($column): bool {
                    return is_string($column) && trim($column) !== '';
                }));
            }
        }

        if($printSeed) Helpers::console("%s",'Seed File: ' . $SeedFile . "\n", "Purple");

        // Preserve literal zero primary keys in seed files instead of letting MySQL treat 0 as AUTO_INCREMENT.
        $sqlModeResults = $this->DBConn->run('SELECT @@SESSION.sql_mode AS sql_mode', [], \PDO::FETCH_ASSOC);
        $originalSqlMode = $sqlModeResults[0][0]['sql_mode'] ?? '';
        $this->DBConn->query("SET SESSION sql_mode = CONCAT_WS(',', @@SESSION.sql_mode, 'NO_AUTO_VALUE_ON_ZERO')");

        $localInserted = 0; $localUpdated = 0;
        try {
            $results = $querier->select($class)->run();
            $resultHashTable = [];
            $resultRows = [];
            $resultMatchTable = [];
            forEach($results as $result){
                $row = $result->toArray();
                $primaryKeyValue = $result->{$result->getPrimaryKey()};
                $resultHashTable[$primaryKeyValue] = hash('sha256', implode('||||', $row));
                $resultRows[$primaryKeyValue] = $row;

                $matchKey = $this->buildSeedMatchKey($row, $seedMatchColumns);
                if ($matchKey !== null) {
                    $resultMatchTable[$matchKey] = $primaryKeyValue;
                }
            }
            
            $handle = fopen($this->seedsPath . $SeedFile, 'r');
            $count = 0; $keys = [];
            if ($handle !== false) {
                while (($data = fgetcsv($handle, 1000, ',', "\"", "\\")) !== false) {

                    // skip first row for csv headers
                    if($count === 0){
                        $keys = $data;
                        ++ $count;
                        continue;
                    }

                    if ($printSeed) print_r($data);

                    $params = [];
                    forEach($data as $index => $d){
                        $params[$keys[$index]] = $d;
                    }

                    $obj = new $class(...$params);
                    $primaryKey = $obj->getPrimaryKey();
                    $seedPrimaryKeyValue = $params[$primaryKey] ?? null;
                    $matchKey = $this->buildSeedMatchKey($params, $seedMatchColumns);

                    if ($matchKey !== null && array_key_exists($matchKey, $resultMatchTable)) {
                        $params[$primaryKey] = $resultMatchTable[$matchKey];
                    } elseif ($matchKey !== null && $seedPrimaryKeyValue !== null && array_key_exists($seedPrimaryKeyValue, $resultHashTable)) {
                        // Preserve tenant-specific rows when seed ids collide on mutable tables like SystemSettings.
                        unset($params[$primaryKey]);
                    }

                    $targetPrimaryKeyValue = $params[$primaryKey] ?? null;
                    foreach ($seedPreserveColumns as $name) {
                        if (isset($resultRows[$targetPrimaryKeyValue]) && array_key_exists($name, $resultRows[$targetPrimaryKeyValue])) {
                            $params[$name] = $resultRows[$targetPrimaryKeyValue][$name];
                        }
                    }
                    $obj = new $class(...$params);
                    $targetHash = hash('sha256', implode('||||', $obj->toArray()));

                    if($targetPrimaryKeyValue === null || !array_key_exists($targetPrimaryKeyValue, $resultHashTable)){
                        $insertedId = $querier->insert($obj)->run();
                        if ($insertedId !== null && !($seedPrimaryKeyValue !== null && (string)$seedPrimaryKeyValue === '0')) {
                            $obj->{$primaryKey} = $insertedId;
                        }
                        $storedRow = $obj->toArray();
                        $storedPrimaryKeyValue = $obj->{$primaryKey} ?? $insertedId;
                        if ($storedPrimaryKeyValue !== null) {
                            $resultHashTable[$storedPrimaryKeyValue] = hash('sha256', implode('||||', $storedRow));
                            $resultRows[$storedPrimaryKeyValue] = $storedRow;
                            $storedMatchKey = $this->buildSeedMatchKey($storedRow, $seedMatchColumns);
                            if ($storedMatchKey !== null) {
                                $resultMatchTable[$storedMatchKey] = $storedPrimaryKeyValue;
                            }
                        }
                        $localInserted++;
                        if($printSeed) Helpers::console("%s", "Adding new seed in $class\n", "Purple");
                    }

                    if(
                        !$seedInsertOnly &&
                        $targetPrimaryKeyValue !== null &&
                        array_key_exists($targetPrimaryKeyValue, $resultHashTable) &&
                        $resultHashTable[$targetPrimaryKeyValue] !== $targetHash
                    ) {
                        $obj->markDirty();
                        $querier->update($obj)->preserveUpdateColumns($seedPreserveColumns)->run();
                        $resultHashTable[$targetPrimaryKeyValue] = $targetHash;
                        $resultRows[$targetPrimaryKeyValue] = $obj->toArray();
                        if ($matchKey !== null) {
                            $resultMatchTable[$matchKey] = $targetPrimaryKeyValue;
                        }
                        $localUpdated++;
                        if($printSeed) Helpers::console("%s", "Updating seed in $class\n", "Purple");
                    }
                }
                fclose($handle);
            } else {
                Helpers::console("%s", $class . "\n", "RedBackground");
            }
        } finally {
            $this->DBConn->query('SET SESSION sql_mode = ' . $this->DBConn->quote($originalSqlMode));
        }
        $this->migrationSummary['seeds_inserted'] += $localInserted;
        $this->migrationSummary['seeds_updated'] += $localUpdated;
        if($printSeed) Helpers::console("%s", "Seed file summary for $class -> inserted: $localInserted, updated: $localUpdated\n", "PurpleMuted");
    }

    private function buildSeedMatchKey(array $row, array $seedMatchColumns): ?string
    {
        if (empty($seedMatchColumns)) {
            return null;
        }

        $parts = [];
        foreach ($seedMatchColumns as $column) {
            if (!array_key_exists($column, $row)) {
                return null;
            }
            $parts[$column] = $row[$column];
        }

        $encoded = json_encode($parts);
        return $encoded === false ? null : $encoded;
    }

    private function shouldInsertSeedsOnly(ReflectionClass $reflectionClass): bool
    {
        if (!$reflectionClass->hasConstant('SEED_INSERT_ONLY')) {
            return false;
        }

        $seedInsertOnly = filter_var(
            $reflectionClass->getConstant('SEED_INSERT_ONLY'),
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        );

        return $seedInsertOnly ?? false;
    }

    /** Per-model opt-in protection for fields on existing seed rows; missing rows still receive defaults. */
    private function seedPreserveColumns(ReflectionClass $reflectionClass): array
    {
        if (!$reflectionClass->hasConstant('SEED_PRESERVE_COLUMNS')) {
            return [];
        }
        $columns = $reflectionClass->getConstant('SEED_PRESERVE_COLUMNS');
        if (!is_array($columns) || array_values($columns) !== $columns) {
            throw new \InvalidArgumentException('SEED_PRESERVE_COLUMNS must be a list of declared non-primary-key columns.');
        }
        $known = [];
        foreach (self::getColumns($reflectionClass->getName()) as $column) {
            if (strpos($column->propertyClass, 'PrimaryKey') === false) {
                $known[$column->propertyName] = true;
            }
        }
        foreach ($columns as $name) {
            if (!is_string($name) || !isset($known[$name])) {
                throw new \InvalidArgumentException('SEED_PRESERVE_COLUMNS must contain declared non-primary-key column names.');
            }
        }
        return array_values(array_unique($columns));
    }

    private function isSeedMetadataConstant(string $key): bool
    {
        return in_array($key, [
            'SEED_CONSTANTS',
            'TABLE',
            'FOREIGN_KEYS',
            'INDEXES',
            'TRIGGERS',
            'FEATURE_SET',
            'SEED_FILE',
            'KEEP_SEEDS_CURRENT',
            'SEED_MATCH_COLUMNS',
            'SEED_INSERT_ONLY',
            'SEED_PRESERVE_COLUMNS'
        ], true);
    }

    /**
     * seedConstants
     * This seeds a table from the constants that are properties of that given class
     * 
     * @param string $class
     * @param array $columns
     * @param bool $printSeed Prints seed data to console
     * 
     * @return void
     */
    private function seedConstants(string $class, array $columns, bool $printSeed) : void
    {
        
        if($printSeed) Helpers::console("%s", 'Seeding Constants from : ' . $class . "\n", "Purple");
        $reflection = new \ReflectionClass($class);
        $seedInsertOnly = $this->shouldInsertSeedsOnly($reflection);
        $seedPreserveColumns = $this->seedPreserveColumns($reflection);
        $constants = $reflection->getConstants();
        $querier = new Querier($this->DBConn);

        $results = $querier->select($class)->run();
        $resultHashTable = [];
        $resultRows = [];
        forEach($results as $result){
            $id = $result->{$result->getPrimaryKey()};
            $resultRows[$id] = $result->toArray();
            $resultHashTable[$id] = hash('sha256', implode('||||', $resultRows[$id]));
        }
        
        $localInserted = 0; $localUpdated = 0;
        $processedSeedValues = [];
        forEach($constants as $key => $value){

            
            if($this->isSeedMetadataConstant($key)) continue;
            if(array_key_exists((string)$value, $processedSeedValues)) continue;
            $processedSeedValues[(string)$value] = true;
            $key = ucwords(strtolower(str_replace('_', ' ', $key)));
            $params = [
                $columns[0]->propertyName => $value,
                $columns[1]->propertyName => $key
            ];
            foreach ($seedPreserveColumns as $name) {
                if (isset($resultRows[$value]) && array_key_exists($name, $resultRows[$value])) {
                    $params[$name] = $resultRows[$value][$name];
                }
            }
            $obj = $seedPreserveColumns ? new $class(...$params) : null;
            // Preserve legacy hashing unless the model opts into field-level protection.
            $seedHash = hash('sha256', implode('||||', $obj ? $obj->toArray() : $params));

            if(!array_key_exists($value, $resultHashTable)){
                $obj = $obj ?? new $class(...$params);
                Helpers::console("%s", "Adding new seed: " . $key . ": " .$value . "\n", "Purple");
                $localInserted++;
                $querier->insert($obj)->run();
            }

            if(
                !$seedInsertOnly &&
                array_key_exists($value, $resultHashTable) &&
                $resultHashTable[$value] !== $seedHash
            ) {
                
                $obj = $obj ?? new $class(...$params);
                $obj->markDirty();
                
                Helpers::console("%s", "Updating seed: " . $key . ": " .$value . "\n", "Purple");
                $localUpdated++;
                $querier->update($obj)->preserveUpdateColumns($seedPreserveColumns)->run();
            }

            
        }
        $this->migrationSummary['seeds_inserted'] += $localInserted;
        $this->migrationSummary['seeds_updated'] += $localUpdated;
        if($printSeed) Helpers::console("%s", "Seed constants summary for $class -> inserted: $localInserted, updated: $localUpdated\n", "PurpleMuted");
    }

    /**
     * disableConstraints
     * SQL needed to disable constraints
     * 
     * @return void
     */
    private function disableConstraints() : void
    {
        $sql = "
            SET @ORIG_FOREIGN_KEY_CHECKS = @@FOREIGN_KEY_CHECKS;
            SET FOREIGN_KEY_CHECKS = 0;
            
            SET @ORIG_UNIQUE_CHECKS = @@UNIQUE_CHECKS;
            SET UNIQUE_CHECKS = 0;
            
            SET @ORIG_TIME_ZONE = @@TIME_ZONE;
            SET TIME_ZONE = '+00:00';
            
            SET @ORIG_SQL_MODE = @@SQL_MODE;
            SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
        ";
        $this->DBConn->query($sql);
    }

    /**
     * enableConstraints
     * SQL needed to enable constraints
     * 
     * @return void
     */
    private function enableConstraints() : void
    {
        $sql = "
            SET FOREIGN_KEY_CHECKS = @ORIG_FOREIGN_KEY_CHECKS;
            SET UNIQUE_CHECKS = @ORIG_UNIQUE_CHECKS;
            SET TIME_ZONE = @ORIG_TIME_ZONE;
            SET SQL_MODE = @ORIG_SQL_MODE;
        ";
        $this->DBConn->query($sql);
    }

    /**
     * fixUserTableOrder
     * This fixes the order of the columns. Right now based on how this particular table is created the entity_id ends up as the first column. 
     * Legacy application-specific repair. Call explicitly only for a compatible Users schema;
     * ordinary model migrations must not change tables outside their selected model scope.
     * 
     * @return void
     */
    public function fixUserTableOrder() : void
    {
        $sql = "
            ALTER TABLE `Users`
            CHANGE `user_id` `user_id` int(11) unsigned NOT NULL auto_increment FIRST,
            CHANGE `user_first_name` `user_first_name` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER `user_id`,
            CHANGE `user_last_name` `user_last_name` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER `user_first_name`,
            CHANGE `user_email` `user_email` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL AFTER `user_last_name`,
            CHANGE `user_password` `user_password` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER `user_email`,
            CHANGE `user_is_active` `user_is_active` tinyint(1) NOT NULL DEFAULT '1' AFTER `user_password`,
            CHANGE `user_is_system` `user_is_system` tinyint(1) NOT NULL DEFAULT '0' AFTER `user_is_active`,
            CHANGE `user_failed_attempts` `user_failed_attempts` int(11) unsigned NOT NULL DEFAULT '0' AFTER `user_is_system`,
            CHANGE `user_last_login` `user_last_login` datetime NULL AFTER `user_failed_attempts`,
            CHANGE `entity_id` `entity_id` int(11) unsigned NULL AFTER `user_last_login`,
            CHANGE `user_token` `user_token` text CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER `entity_id`,
            CHANGE `user_pin` `user_pin` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER `user_token`;
        ";

        $this->DBConn->query($sql);
    }
}
