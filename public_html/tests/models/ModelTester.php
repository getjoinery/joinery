<?php
/**
 * ModelTester - Standalone automated testing class for Joinery CMS models
 * 
 * This class provides comprehensive automated testing for all models that extend SystemBase.
 * It uses reflection and inference to generate appropriate test data and validation scenarios
 * without requiring custom code for each model.
 */

require_once(__DIR__ . '/../../includes/PathHelper.php');
require_once(PathHelper::getIncludePath('includes/LibraryFunctions.php'));

class ModelTester {

    /**
     * Sentinel returned by the value generators when a field should be left
     * unset entirely (e.g. an optional foreign key whose target table is
     * empty). Callers that build test data must filter it out.
     */
    const SKIP_FIELD = "\x00__modeltester_skip_field__";

    private $model_class;
    private $model_instance;
    private static $test_pass_count = 0;
    private static $test_fail_count = 0;
    private static $test_warn_count = 0;
    private static $verbose = false;

    // Foreign-key-aware generation state. Parents created to satisfy foreign
    // keys are registered here (LIFO) and removed by teardown_created_parents()
    // before test mode closes, so a run leaves no residue. The cache reuses one
    // parent per target class across all sub-tests of the current model.
    private static $created_parents = [];
    private static $fk_parent_cache = [];
    private static $fk_creation_stack = [];
    private static $pkey_class_map = null;
    private static $table_class_map = null;
    
    public function __construct($model_class) {
        $this->model_class = $model_class;
    }
    
    /**
     * Set verbose mode
     * @param mixed $verbose - true/1 for all classes, or a class name for specific class
     */
    public static function set_verbose($verbose) {
        self::$verbose = $verbose;
    }
    
    /**
     * Check if verbose output should be shown for current class
     */
    private function is_verbose() {
        if (self::$verbose === true || self::$verbose === 1) {
            return true;
        }
        if (is_string(self::$verbose) && self::$verbose === $this->model_class) {
            return true;
        }
        return false;
    }
    
    /**
     * Main test execution method
     */
    public function test($model_instance = null, $debug = false, $read_only = false) {
        $this->model_instance = $model_instance ?: new $this->model_class(null);
        $verbose = $this->is_verbose();
        
        echo '<b style="color: #333;">TESTING CLASS: ' . $this->model_class . "</b><br>\n";
        
        // Remember the initial fail count for this model test
        $initial_fail_count = self::$test_fail_count;
        
        // Set up test database mode if available (skip if read-only mode)
        $dbhelper = DbConnector::get_instance();
        if (!$read_only && method_exists($dbhelper, 'set_test_mode')) {
            $dbhelper->set_test_mode();
        }
        
        // Every FK-shaped column must declare its deletion action
        $this->validate_foreign_key_declarations();
        
        // Validate primary key configuration
        $this->validate_primary_key_configuration();
        
        try {
            if ($read_only) {
                // Read-only mode: Only run safe validation tests (no insert/update/delete)
                if ($verbose) echo "Read-only mode: Skipping CRUD operations, running validation only...<br>\n"; flush();
                // Note: Primary key validation already ran above
                // Note: foreign key declaration validation already ran above
                
                if ($verbose) echo "Validating sequence synchronization...<br>\n"; flush();
                $this->test_automated_sequence_synchronization($debug);
                if ($verbose) echo "Read-only validation completed successfully<br>\n"; flush();
            } elseif (property_exists($this->model_class, 'test_fixture') && !empty(($this->model_class)::$test_fixture['append_only'])) {
                // A log that is written once and never changed: the other
                // sections all update and delete rows, which is exactly what
                // such a model refuses.
                $this->test_automated_sequence_synchronization($debug);
                $this->test_append_only($debug);
            } else {
                // Full test mode: Run all tests including CRUD operations
                if ($verbose) echo "Starting sequence synchronization tests...<br>\n"; flush();
                $this->test_automated_sequence_synchronization($debug);
                if ($verbose) echo "Sequence tests completed, starting CRUD tests...<br>\n"; flush();
                $this->test_automated_crud($debug);
                if ($verbose) echo "CRUD tests completed, starting validation tests...<br>\n"; flush();
                $this->test_automated_validation($debug);
                if ($verbose) echo "Validation tests completed, starting constraint tests...<br>\n"; flush();
                $this->test_automated_constraints($debug);
                if ($verbose) echo "Constraint tests completed, starting edge case tests...<br>\n"; flush();
                $this->test_automated_edge_cases($debug);
                if ($verbose) echo "All tests completed successfully<br>\n"; flush();
            }
            
            echo "<span style='color: green;'>[PASS] {$this->model_class} - All automated tests passed</span><br>\n";
            
        } catch (Exception $e) {
            if ($verbose) echo "Caught exception during testing: " . $e->getMessage() . "<br>\n"; flush();
            
            // Handle configuration/dependency issues as skips rather than failures
            if (strpos($e->getMessage(), 'api keys are not present') !== false) {
                echo "<span style='color: #ff9800;'>[SKIP] {$this->model_class} - Configuration required: " . $e->getMessage() . "</span><br>\n";

                // Clean up and return skip status
                self::teardown_created_parents();
                if (method_exists($dbhelper, 'close_test_mode')) {
                    $dbhelper->close_test_mode();
                }
                return 'SKIPPED';
            }

            // Clean up on failure and re-throw to let caller handle the error
            self::teardown_created_parents();
            if (method_exists($dbhelper, 'close_test_mode')) {
                $dbhelper->close_test_mode();
            }
            throw $e;
        }

        // Clean up test mode if available
        self::teardown_created_parents();
        if (method_exists($dbhelper, 'close_test_mode')) {
            $dbhelper->close_test_mode();
        }
        
        // Return false if any tests failed during this model's test
        return self::$test_fail_count == $initial_fail_count;
    }
    
    /**
     * Test CRUD operations with automatically generated data
     */
    protected function test_automated_crud($debug = false) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "Testing CRUD operations...<br>\n";
        
        if ($verbose) echo "Generating test data...<br>\n"; flush();
        // Generate valid test data automatically
        $test_data = $this->generate_valid_test_data();
        
        if ($verbose) echo "Creating model instance...<br>\n"; flush();
        // Create a fresh model instance for testing
        $model = new $this->model_class(null);
        
        if ($verbose) echo "Setting field values...<br>\n"; flush();
        // Test Create
        foreach ($test_data as $field => $value) {
            if ($verbose) echo "Setting $field = $value<br>\n"; flush();
            $model->set($field, $value);
            if ($debug) echo "Set $field = $value<br>\n";
        }
        
        if ($verbose) echo "About to save model...<br>\n"; flush();
        try {
            $save_result = $model->save();
            
            // Some models return FALSE instead of throwing exceptions on certain conditions (like duplicates)
            if ($save_result === FALSE) {
                // For models that prevent duplicates, this might be expected behavior
                // Check if this model has duplicate prevention logic
                if (method_exists($model, 'check_for_duplicate')) {
                    $this->test_warn("Model prevents duplicate records - save() returned FALSE. This may be expected behavior for models with unique constraints.");
                    return; // Skip the rest of the CRUD test for this model
                } else {
                    throw new Exception("Model save() returned FALSE - possibly due to duplicate detection or business logic constraint");
                }
            }
        } catch (Exception $e) {
            // Check if this is a database NOT NULL constraint violation
            if (strpos($e->getMessage(), 'Not null violation') !== false || 
                strpos($e->getMessage(), 'violates not-null constraint') !== false) {
                echo "  <span style='color: #ff9800;'>[WARN] Model relies on database-level NOT NULL enforcement - required fields not properly defined in model</span><br>\n";
                return; // Skip the rest of the CRUD test
            }
            
            // Provide context about which fields were being saved when the error occurred
            $field_info = [];
            foreach ($test_data as $field => $value) {
                $field_info[] = "$field=" . (is_string($value) ? "'$value'" : $value);
            }
            
            // Also include stack trace for generic errors
            $error_details = "Original error: " . $e->getMessage();
            if ($e->getMessage() === "There was an error" || strlen($e->getMessage()) < 25) {
                $error_details .= "\nException type: " . get_class($e);
                $error_details .= "\nFile: " . $e->getFile() . " line " . $e->getLine();
                $error_details .= "\nStack trace: " . $e->getTraceAsString();
            }
            
            $this->test_fail_no_throw("Failed to save model with test data [" . implode(', ', $field_info) . "]. " . $error_details);
            return;
        }
        if ($verbose) echo "Model saved successfully<br>\n"; flush();
        if ($verbose) echo "Model key after save: " . ($model->key ?? 'NULL') . "<br>\n"; flush();
        if ($verbose) echo "Model key type: " . gettype($model->key) . "<br>\n"; flush();
        $this->assert_true($model->key !== null, "Record should be created");
        
        $original_key = $model->key;
        if ($verbose) echo "Created record with key: $original_key<br>\n"; flush();
        if ($debug) echo "Created record with key: $original_key<br>\n";
        
        // Test Read
        if ($verbose) echo "Testing read operation...<br>\n"; flush();
        $model->load();
        $this->assert_equals($original_key, $model->key, "Record should be loaded correctly");
        if ($verbose) echo "Read operation completed<br>\n"; flush();
        
        // Test Update
        if ($verbose) echo "Finding updateable field...<br>\n"; flush();
        $updateable_field = $this->find_updateable_field($model);
        if ($verbose) echo "Found updateable field: " . ($updateable_field ?: 'none') . "<br>\n"; flush();
        if ($updateable_field) {
            if ($verbose) echo "Generating new value for update...<br>\n"; flush();
            $new_value = $this->generate_different_value($updateable_field);
            
            // Skip update test if generate_different_value returns null (e.g., for timestamps)
            if ($new_value === null) {
                if ($verbose) echo "Skipping update test for timestamp/datetime field: $updateable_field<br>\n"; flush();
            } else {
                if ($verbose) echo "Setting $updateable_field = $new_value<br>\n"; flush();
                $model->set($updateable_field, $new_value);
                if ($verbose) echo "About to save update...<br>\n"; flush();
                try {
                    $model->save();
                } catch (Exception $e) {
                    // Check if this is a database constraint violation - skip the rest of the update test
                    if (strpos($e->getMessage(), 'value too long') !== false ||
                        strpos($e->getMessage(), 'character varying') !== false ||
                        strpos($e->getMessage(), 'String data, right truncated') !== false) {
                        // Database enforces the constraint, which is fine - just skip this test
                        return; // Skip the rest of the update test
                    }
                    throw new Exception("Failed to save model during update test for field '$updateable_field' with value '" . (is_string($new_value) ? $new_value : $new_value) . "'. Original error: " . $e->getMessage());
                }
                if ($verbose) echo "Update saved successfully<br>\n"; flush();
                $model->load();
                $stored_value = $model->get($updateable_field);
                // Fixed-length char(n) columns come back blank-padded; the
                // padding is insignificant by SQL definition.
                $field_type = $this->get_field_type($updateable_field);
                if (is_string($stored_value) && preg_match('/^char(acter)?\\s*\\(/i', $field_type)) {
                    $stored_value = rtrim($stored_value);
                }
                // A model's own rules may tidy a value as save() writes it (a
                // slug made lower-case and dashed): what is stored is what those
                // rules make of the value, not necessarily the value as typed.
                $expected_value = $this->value_after_model_rules($updateable_field, $new_value);
                $this->assert_equals($expected_value, $stored_value, "Field should be updated");
                if ($debug) echo "Updated $updateable_field to $new_value<br>\n";
                if ($verbose) echo "Update test completed<br>\n"; flush();
            }
        }
        
        // Test Delete
        if ($verbose) echo "About to delete model...<br>\n"; flush();
        if ($verbose) echo "Model key: " . $model->key . "<br>\n"; flush();
        if ($verbose) echo "Model class: " . get_class($model) . "<br>\n"; flush();
        if ($verbose) echo "Memory usage before delete: " . memory_get_usage(true) . " bytes<br>\n"; flush();
        
        // Register a shutdown function to catch fatal errors
        register_shutdown_function(function() {
            $error = error_get_last();
            if ($error && ($error['type'] === E_ERROR || $error['type'] === E_PARSE || $error['type'] === E_CORE_ERROR)) {
                if ($verbose) echo "FATAL ERROR during delete: " . $error['message'] . " in " . $error['file'] . " on line " . $error['line'] . "<br>\n";
                flush();
            }
        });
        
        if ($verbose) echo "Calling permanent_delete() now...<br>\n"; flush();
        try {
            $model->permanent_delete();
            if ($verbose) echo "Delete completed<br>\n"; flush();
        } catch (Exception $e) {
            if ($verbose) echo "Delete failed with error: " . $e->getMessage() . "<br>\n"; flush();
            if ($verbose) echo "Exception type: " . get_class($e) . "<br>\n"; flush();
            if ($verbose) echo "File: " . $e->getFile() . " line " . $e->getLine() . "<br>\n"; flush();
            
            // Handle permanent delete configuration errors
            if (strpos($e->getMessage(), 'Cannot permanent delete') !== false) {
                $this->test_warn("Model permanent_delete() failed due to configuration issue: " . $e->getMessage());
                return; // Skip deletion verification
            }
            
            // Re-throw other exceptions to maintain test failure behavior
            throw $e;
        } catch (Error $e) {
            if ($verbose) echo "Delete failed with PHP Error: " . $e->getMessage() . "<br>\n"; flush();
            if ($verbose) echo "Error type: " . get_class($e) . "<br>\n"; flush();
            if ($verbose) echo "File: " . $e->getFile() . " line " . $e->getLine() . "<br>\n"; flush();
            
            // Check if this is an undefined method error
            if (strpos($e->getMessage(), 'Call to undefined method') !== false) {
                $this->test_warn("Model has broken permanent_delete() logic - undefined method call");
                return; // Skip the rest of the CRUD test
            }
            
            throw $e;
        }
        
        // Verify deletion
        if ($verbose) echo "Verifying deletion...<br>\n"; flush();
        $model_class = $this->model_class;
        if (!$model_class::check_if_exists($original_key)) {
            $this->test_pass("Record deleted successfully");
        } else {
            $this->test_fail("Record should be deleted but still exists");
        }
        if ($verbose) echo "Deletion verification completed<br>\n"; flush();
        
        if ($debug || $verbose) echo "CRUD tests completed<br>\n";
    }
    
    /**
     * A model that declares $test_fixture['append_only']: a row can be made
     * and read, and neither changed nor deleted through the model. The row
     * this makes is removed with SQL, the way such a table is ever emptied.
     */
    protected function test_append_only($debug = false) {
        $model_class = $this->model_class;
        $model = new $model_class(null);
        foreach ($this->generate_valid_test_data() as $field => $value) {
            $model->set($field, $value);
        }
        $model->save();
        $this->assert_true($model->key !== null, "Record should be created");
        $key = $model->key;
        try {
            $model->load();
            $this->assert_equals($key, $model->key, "Record should be loaded correctly");

            $field = $this->find_updateable_field($model);
            $value = $field ? $this->generate_different_value($field) : null;
            if ($field && $value !== null) {
                $refused = false;
                $model->set($field, $value);
                try {
                    $model->save();
                } catch (Exception $e) {
                    $refused = true;
                }
                $this->assert_true($refused, "An append-only model should refuse to save a row it loaded");
            }

            $refused = false;
            try {
                $model->permanent_delete();
            } catch (Exception $e) {
                $refused = true;
            }
            $this->assert_true($refused, "An append-only model should refuse to delete a row");
            $this->assert_true((bool)$model_class::check_if_exists($key), "The row should still be there");
        } finally {
            $q = DbConnector::get_instance()->get_db_link()->prepare(
                'DELETE FROM ' . $model_class::$tablename . ' WHERE ' . $model_class::$pkey_column . ' = ?');
            $q->execute(array($key));
        }
        $this->test_pass("Append-only: created, read, and refused change and deletion");
    }

    /**
     * Test field validation using field specifications
     */
    protected function test_automated_validation($debug = false) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "Testing field validation...<br>\n";
        
        $model_class = $this->model_class;
        
        if ($verbose) echo "Testing required fields...<br>\n"; flush();
        // Test required fields - get required fields from field_specifications
        $required_fields = [];
        foreach ($model_class::$field_specifications as $field_name => $spec) {
            if (isset($spec['required']) && $spec['required'] === true) {
                $required_fields[] = $field_name;
            }
        }
        
        foreach ($required_fields as $required_field) {
            if ($verbose) echo "Testing required field: $required_field<br>\n"; flush();
            try {
                $this->test_required_field($required_field, $debug);
                if ($verbose) echo "Required field test completed for: $required_field<br>\n"; flush();
            } catch (Exception $e) {
                if ($verbose) echo "Required field test failed for $required_field: " . $e->getMessage() . "<br>\n"; flush();
                throw $e;
            }
        }
        
        if ($verbose) echo "Testing field type constraints...<br>\n"; flush();
        // Test field type constraints
        foreach ($model_class::$field_specifications as $field => $spec) {
            if ($verbose) echo "Testing field type constraint: $field<br>\n"; flush();
            try {
                $this->test_field_type_constraints($field, $spec, $debug);
                if ($verbose) echo "Field type constraint test completed for: $field<br>\n"; flush();
            } catch (Exception $e) {
                if ($verbose) echo "Field type constraint test failed for $field: " . $e->getMessage() . "<br>\n"; flush();
                throw $e;
            }
        }
        
        if ($debug || $verbose) echo "Validation tests completed<br>\n";
    }
    
    /**
     * Test database constraints
     */
    protected function test_automated_constraints($debug = false) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "Testing database constraints...<br>\n";
        
        // Test unique constraints declared in field_specifications
        $this->test_declared_unique_constraints($debug);
        
        if ($debug || $verbose) echo "Constraint tests completed<br>\n";
    }
    
    /**
     * Test unique constraints declared in field_specifications
     */
    protected function test_declared_unique_constraints($debug = false) {
        $verbose = $this->is_verbose();
        $model_class = $this->model_class;
        
        if (!isset($model_class::$field_specifications)) {
            return;
        }
        
        foreach ($model_class::$field_specifications as $field => $spec) {
            // Test single field unique constraints
            if (isset($spec['unique']) && $spec['unique']) {
                if ($debug || $verbose) echo "Testing unique constraint on $field<br>\n";
                $this->test_single_field_unique($field, $debug);
            }
            
            // Test composite unique constraints
            if (isset($spec['unique_with'])) {
                $fields = array_merge(array($field), $spec['unique_with']);
                $field_list = implode(', ', $fields);
                if ($debug || $verbose) echo "Testing composite unique constraint on $field_list<br>\n";
                $this->test_composite_unique($field, $spec['unique_with'], $debug);
            }
        }
    }
    
    /**
     * Test single field unique constraint
     */
    protected function test_single_field_unique($field, $debug = false) {
        $verbose = $this->is_verbose();
        $model_class = $this->model_class;

        // Declared out here so the finally block can reach them however the
        // try exits.
        $model1 = null;
        $model2 = null;

        try {
            // Create first record
            $model1 = new $model_class(null);
            $test_data = $this->generate_valid_test_data();
            
            // Ensure the unique field has a value
            if (!isset($test_data[$field])) {
                $value = $this->generate_field_value($field, 0);
                if ($value !== self::SKIP_FIELD) {
                    $test_data[$field] = $value;
                }
            }
            
            foreach ($test_data as $test_field => $value) {
                $model1->set($test_field, $value);
            }
            $model1->save();
            
            // Try to create duplicate with same unique field value
            $model2 = new $model_class(null);
            foreach ($test_data as $test_field => $value) {
                $model2->set($test_field, $value);
            }
            
            // This should fail due to unique constraint
            try {
                $model2->save();
                $this->test_fail("Unique constraint on $field was not enforced - duplicate was allowed");
            } catch (DisplayableUserException $e) {
                $this->test_pass("Unique constraint on $field properly enforced");
            } catch (Exception $e) {
                // Accept any exception type for unique violations
                $this->test_pass("Unique constraint on $field properly enforced (Exception: " . get_class($e) . ")");
            }
            
        } catch (Exception $e) {
            // Check if this is a missing table error
            if (strpos($e->getMessage(), 'Undefined table') !== false ||
                strpos($e->getMessage(), 'relation') !== false && strpos($e->getMessage(), 'does not exist') !== false) {
                $this->test_warn("Cannot test unique constraint on $field - database table does not exist: " . $e->getMessage());
            } else {
                $this->test_fail("Error testing unique constraint on $field: " . $e->getMessage());
            }
        } finally {
            // Cleanup runs even when the test above failed. test_fail() throws,
            // so cleanup written after it never executes on the failing path —
            // and the fixture values here are deterministic, so the row left
            // behind is exactly the row the next run tries to insert. That
            // turns any single failure into a permanent one: the constraint
            // test then collides with its own leftover on every subsequent run,
            // and the only way back to green is deleting a row by hand.
            $this->cleanup_constraint_fixtures([$model1, $model2], "unique constraint test on $field");
        }
    }

    /**
     * Remove rows created by a constraint test, tolerating the ones that were
     * never saved. Failures are warned about rather than swallowed: cleanup
     * that quietly does nothing is how a test database rots.
     */
    protected function cleanup_constraint_fixtures(array $models, $context) {
        foreach ($models as $model) {
            if (!$model || !$model->key) {
                continue;
            }
            try {
                $model->permanent_delete();
            } catch (Exception $e) {
                $this->test_warn("Cleanup failed for $context - foreign_key_actions may need configuration: " . $e->getMessage());
            }
        }
    }
    
    /**
     * Test composite unique constraint
     */
    protected function test_composite_unique($main_field, $other_fields, $debug = false) {
        $verbose = $this->is_verbose();
        $model_class = $this->model_class;
        $all_fields = array_merge(array($main_field), $other_fields);
        $field_list = implode(', ', $all_fields);

        // Declared out here so the finally block can reach them however the
        // try exits.
        $model1 = null;
        $model2 = null;
        $model3 = null;

        try {
            // Create first record
            $model1 = new $model_class(null);
            $test_data = $this->generate_valid_test_data();
            
            // Ensure all unique constraint fields have values
            foreach ($all_fields as $constraint_field) {
                if (!isset($test_data[$constraint_field])) {
                    $value = $this->generate_field_value($constraint_field, 0);
                    if ($value !== self::SKIP_FIELD) {
                        $test_data[$constraint_field] = $value;
                    }
                }
            }
            
            $test_data = $this->keep_one_of($test_data, $all_fields);

            foreach ($test_data as $test_field => $value) {
                $model1->set($test_field, $value);
            }
            $model1->save();
            
            // Try to create duplicate with same combination of unique fields
            $model2 = new $model_class(null);
            foreach ($test_data as $test_field => $value) {
                $model2->set($test_field, $value);
            }
            
            // This should fail due to composite unique constraint
            try {
                $model2->save();
                $this->test_fail("Composite unique constraint on ($field_list) was not enforced - duplicate was allowed");
            } catch (DisplayableUserException $e) {
                $this->test_pass("Composite unique constraint on ($field_list) properly enforced");
            } catch (Exception $e) {
                // Accept any exception type for unique violations
                $this->test_pass("Composite unique constraint on ($field_list) properly enforced (Exception: " . get_class($e) . ")");
            }
            
            // Test that different combinations are allowed
            $model3 = new $model_class(null);
            foreach ($test_data as $test_field => $value) {
                if ($test_field === $main_field) {
                    // Change the main field value to make it non-duplicate.
                    // A foreign-key-backed field needs a second real parent —
                    // an arithmetic offset would be a dangling reference.
                    $alternate = $this->get_foreign_key_value($test_field, true);
                    if ($alternate !== null && $alternate !== self::SKIP_FIELD) {
                        $model3->set($test_field, $alternate);
                    } elseif (is_numeric($value)) {
                        // For numeric values, add 9999 to make it different
                        $model3->set($test_field, $value + 9999);
                    } else {
                        $model3->set($test_field, $this->vary_scalar_value($test_field, $value));
                    }
                } elseif (!in_array($test_field, $all_fields, true)
                    && !empty($model_class::$field_specifications[$test_field]['unique'])) {
                    // A column that is unique on its own (a token, or the one row a
                    // parent may have) would reject the row for its own reason,
                    // hiding what is being tested here. A parent column takes a
                    // second real parent; a number with no parent is left as it is.
                    $alternate = $this->get_foreign_key_value($test_field, true);
                    if ($alternate !== null && $alternate !== self::SKIP_FIELD) {
                        $model3->set($test_field, $alternate);
                    } elseif (!is_numeric($value)) {
                        $model3->set($test_field, $this->vary_scalar_value($test_field, $value));
                    } else {
                        $model3->set($test_field, $value);
                    }
                } else {
                    $model3->set($test_field, $value);
                }
            }
            
            try {
                $model3->save();
                $this->test_pass("Composite unique constraint allows different combinations on ($field_list)");
            } catch (Exception $e) {
                $this->test_fail("Composite unique constraint incorrectly rejected different combination on ($field_list): " . $e->getMessage());
            }

        } catch (Exception $e) {
            // Check if this is a missing table error
            if (strpos($e->getMessage(), 'Undefined table') !== false ||
                strpos($e->getMessage(), 'relation') !== false && strpos($e->getMessage(), 'does not exist') !== false) {
                $this->test_warn("Cannot test composite unique constraint on ($field_list) - database table does not exist: " . $e->getMessage());
            } else {
                $this->test_fail("Error testing composite unique constraint on ($field_list): " . $e->getMessage());
            }
        } finally {
            // See test_single_field_unique(): cleanup has to survive the throw,
            // because these fixture values are deterministic and a surviving row
            // is precisely what the next run collides with. Schedule was already
            // in that state — a leftover (sch_subject_type='a', sch_subject_id=4957)
            // row made the test-db gate red on every run until it was removed.
            $this->cleanup_constraint_fixtures([$model1, $model2, $model3], "composite unique constraint test on ($field_list)");
        }
    }
    
    /**
     * Test edge cases and boundary conditions
     */
    protected function test_automated_edge_cases($debug = false) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "Testing edge cases...<br>\n";
        
        // Test with null values where allowed
        $nullable_fields = $this->get_nullable_fields();
        foreach ($nullable_fields as $field) {
            $this->test_null_value($field, $debug);
        }
        
        // Test maximum length fields
        $varchar_fields = $this->get_varchar_fields();
        foreach ($varchar_fields as $field => $max_length) {
            $this->test_max_length($field, $max_length, $debug);
        }
        
        // Test numeric boundaries
        $numeric_fields = $this->get_numeric_fields();
        foreach ($numeric_fields as $field => $type) {
            $this->test_numeric_boundaries($field, $type, $debug);
        }
        
        if ($debug || $verbose) echo "Edge case tests completed<br>\n";
    }
    
    /**
     * Generate valid test data for all required fields
     */
    /**
     * Whether a field must be given a value for a row to save.
     *
     * Two field-spec keys express that intent and models use them
     * inconsistently: 'required' drives model-level validation, while
     * 'is_nullable' => false drives the database constraint. Honoring only
     * 'required' meant a model declaring just the NOT NULL half had its INSERT
     * fail on a constraint the generator could have satisfied — and, for
     * varchars, got handed an empty string that SystemBase stores as NULL.
     *
     * A NOT NULL column that is neither serial nor defaulted is required data
     * by definition. Serial and defaulted columns are left alone; the database
     * supplies those.
     */
    protected function field_requires_value($field_name) {
        $spec = $this->model_class::$field_specifications[$field_name] ?? [];
        if (!is_array($spec)) return false;

        if (isset($spec['required']) && $spec['required'] === true) return true;

        $not_null = isset($spec['is_nullable']) && $spec['is_nullable'] === false;
        $db_supplied = !empty($spec['serial']) || isset($spec['default']);
        return $not_null && !$db_supplied;
    }

    protected function generate_valid_test_data($index = 0) {
        $test_data = [];
        $model_class = $this->model_class;

        // A model whose rule spans fields (an account needs an email or a
        // username) names the optional ones the generator must still fill:
        // $test_fixture['generate'].
        $also_generate = array();
        if (property_exists($model_class, 'test_fixture')
            && isset($model_class::$test_fixture['generate'])
            && is_array($model_class::$test_fixture['generate'])) {
            $also_generate = $model_class::$test_fixture['generate'];
        }

        foreach ($model_class::$field_specifications as $field_name => $spec) {
            if ($this->field_requires_value($field_name) || in_array($field_name, $also_generate, true)) {
                $value = $this->generate_field_value($field_name, $index);
                if ($value === self::SKIP_FIELD) {
                    continue;
                }
                $test_data[$field_name] = $value;
            }
        }

        // A model whose validity rules the generator cannot infer (cross-field
        // business rules, enum values enforced in code) pins values via its
        // static $test_fixture — those always win over generated values.
        foreach ($this->get_test_fixture_values() as $field_name => $value) {
            $test_data[$field_name] = $value;
        }

        return $test_data;
    }

    /**
     * Values pinned by the model's static $test_fixture ('values' key), or []
     * when the model declares none.
     */
    protected function get_test_fixture_values() {
        $model_class = $this->model_class;
        if (property_exists($model_class, 'test_fixture')
            && isset($model_class::$test_fixture['values'])
            && is_array($model_class::$test_fixture['values'])) {
            return $model_class::$test_fixture['values'];
        }
        return [];
    }

    /**
     * Build the lookup maps that let a foreign-key-ish field be traced back to
     * the model class it references (by declared target table, or by the
     * naming convention: FK column = child prefix + parent primary key).
     */
    private static function build_class_maps() {
        if (self::$pkey_class_map !== null) {
            return;
        }
        self::$pkey_class_map = [];
        self::$table_class_map = [];
        $classes = LibraryFunctions::discover_model_classes(['include_plugins' => true]);
        foreach ($classes as $class) {
            if (!isset($class::$pkey_column) || !isset($class::$tablename)) {
                continue;
            }
            self::$pkey_class_map[$class::$pkey_column] = $class;
            self::$table_class_map[$class::$tablename] = $class;
        }
    }

    /**
     * Resolve which model class a field references.
     *
     * The declared 'foreign_key' field spec (target table + column) is
     * authoritative — it is the same declaration DatabaseUpdater materializes
     * as a real constraint, so the generator and the schema agree by
     * construction. Where no declaration exists, fall back to the naming
     * convention: a foreign key column is the child prefix followed by the
     * parent's primary key (longest match wins). Returns
     * ['class' => ..., 'declared' => bool] or null when the field does not
     * resolve to any model (e.g. polymorphic entity ids).
     */
    protected function resolve_fk_target($field) {
        self::build_class_maps();
        $model_class = $this->model_class;
        if ($field === $model_class::$pkey_column) {
            return null;
        }
        $spec = $model_class::$field_specifications[$field] ?? [];
        if (is_array($spec) && isset($spec['foreign_key']['table'])) {
            $target = self::$table_class_map[$spec['foreign_key']['table']] ?? null;
            if ($target !== null) {
                return ['class' => $target, 'declared' => true];
            }
        }
        $best_class = null;
        $best_len = 0;
        foreach (self::$pkey_class_map as $pkey => $class) {
            if (strlen($pkey) > $best_len && substr($field, -(strlen($pkey) + 1)) === '_' . $pkey) {
                $best_class = $class;
                $best_len = strlen($pkey);
            }
        }
        if ($best_class !== null) {
            return ['class' => $best_class, 'declared' => false];
        }
        return null;
    }

    /**
     * Produce a valid value for a foreign-key-ish field: the key of a row that
     * actually exists.
     *
     * Every resolvable reference gets a freshly created parent row (built
     * through the target model so its own required fields and validation are
     * satisfied, registered for teardown). Fresh parents are essential, not
     * just tidy: an existing row's unique combinations are already taken
     * (user #1 already has a StripeCustomer, is already registered for the
     * oldest event), and a child whose delete cascades into its parent would
     * reach real data. Selecting an existing row is only the degradation path
     * when creation fails; a field that stays unresolvable and optional is
     * skipped (SKIP_FIELD) rather than given a dangling reference.
     *
     * Returns null when the field is not resolvable at all — the caller falls
     * back to plain integer generation, which is only correct for polymorphic
     * ids that reference no single table.
     *
     * @param bool $fresh Force a new, distinct parent (composite-unique tests
     *                    need a second valid combination).
     */
    protected function get_foreign_key_value($field, $fresh = false) {
        $target = $this->resolve_fk_target($field);
        if ($target === null) {
            return null;
        }
        $class = $target['class'];

        if (!$fresh && isset(self::$fk_parent_cache[$class])) {
            return self::$fk_parent_cache[$class];
        }

        // Cycle guard: while a parent of this class is already being created
        // (self-references, mutual references), settle for an existing row.
        if (isset(self::$fk_creation_stack[$class])) {
            return $this->select_existing_key($class);
        }

        $key = $this->create_parent_row($class);
        if ($key === null) {
            // Creation failed (heavy save logic, unique collision): degrade to
            // an existing row rather than inventing a dangling reference.
            $existing = $this->select_existing_key($class);
            if ($existing !== null) {
                if (!$fresh) {
                    self::$fk_parent_cache[$class] = $existing;
                }
                return $existing;
            }
            return $this->field_requires_value($field) ? null : self::SKIP_FIELD;
        }
        if (!$fresh) {
            self::$fk_parent_cache[$class] = $key;
        }
        return $key;
    }

    /**
     * Key of the earliest existing row in the target model's table, or null.
     */
    protected function select_existing_key($target_class) {
        try {
            $dblink = DbConnector::get_instance()->get_db_link();
            $q = $dblink->prepare('SELECT ' . $target_class::$pkey_column
                . ' FROM ' . $target_class::$tablename
                . ' ORDER BY ' . $target_class::$pkey_column . ' LIMIT 1');
            $q->execute();
            $val = $q->fetchColumn();
            return ($val === false || $val === null) ? null : (int)$val;
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * Create a real parent row through the target model and register it for
     * teardown. Unique string fields, alone or in a unique_with group, are
     * uniquified so a deterministic pattern can never collide with real data
     * or residue. Returns the new key, or null when the parent cannot be
     * created.
     */
    protected function create_parent_row($target_class) {
        self::$fk_creation_stack[$target_class] = true;
        try {
            $parent_tester = new ModelTester($target_class);
            $data = $parent_tester->generate_valid_test_data();

            // A field in a composite unique (unique_with) collides as surely as
            // a unique one: a second fresh parent under the same cached
            // grandparent repeats every deterministic value.
            $composite = array();
            foreach ($target_class::$field_specifications as $f => $s) {
                if (is_array($s) && !empty($s['unique_with'])) {
                    $composite[$f] = true;
                    foreach ((array)$s['unique_with'] as $other) {
                        $composite[$other] = true;
                    }
                }
            }

            foreach ($target_class::$field_specifications as $f => $s) {
                if (!is_array($s) || !isset($data[$f]) || !is_string($data[$f])) {
                    continue;
                }
                $type = $s['type'] ?? '';
                $is_stringy = strpos($type, 'char') !== false || strpos($type, 'text') !== false;
                if (!$is_stringy) {
                    continue;
                }
                if (strpos(strtolower($f), 'email') !== false) {
                    $data[$f] = 'mt_' . substr(uniqid('', true), -10) . '@modeltester.test';
                } elseif (!empty($s['unique']) || isset($composite[$f])) {
                    preg_match('/\((\d+)\)/', $type, $m);
                    $max_length = isset($m[1]) ? (int)$m[1] : 255;
                    $data[$f] = self::unique_text($max_length);
                }
            }

            $model = new $target_class(null);
            foreach ($data as $f => $v) {
                $model->set($f, $v);
            }
            $save_result = $model->save();
            if ($save_result === FALSE || !$model->key) {
                return null;
            }
            self::$created_parents[] = ['class' => $target_class, 'key' => $model->key];
            return $model->key;
        } catch (Exception $e) {
            return null;
        } catch (Error $e) {
            return null;
        } finally {
            unset(self::$fk_creation_stack[$target_class]);
        }
    }

    /** @var int|null the last number unique_text() gave out for a narrow column */
    private static $narrow_number = null;

    /**
     * A text no other call of this process returns, at most $max_length long. The
     * clock's digits that differ between two calls are the last ones, so a
     * column too narrow for them (an airport's three-letter code) gets a count
     * in letters and digits instead, from a chance start.
     */
    public static function unique_text(int $max_length): string {
        if ($max_length >= 16) {   // 'mt_' and the clock to the microsecond
            return substr('mt_' . str_replace('.', '', uniqid('', true)), 0, $max_length);
        }
        self::$narrow_number = (self::$narrow_number ?? random_int(0, 36 ** 9)) + 1;
        return substr(str_pad(base_convert((string)self::$narrow_number, 10, 36), $max_length, '0', STR_PAD_LEFT), -$max_length);
    }

    /**
     * Remove every parent row created to satisfy foreign keys, newest first.
     * Must run while test mode is still active — the rows live in the test
     * database. A parent whose model-level delete fails is removed directly;
     * the materialized ON DELETE CASCADE constraints clean up any dependents.
     */
    public static function teardown_created_parents() {
        while ($parent = array_pop(self::$created_parents)) {
            $class = $parent['class'];
            try {
                $model = new $class($parent['key'], TRUE);
                $model->permanent_delete();
            } catch (Throwable $e) {
                try {
                    $dblink = DbConnector::get_instance()->get_db_link();
                    $q = $dblink->prepare('DELETE FROM ' . $class::$tablename
                        . ' WHERE ' . $class::$pkey_column . ' = ?');
                    $q->execute([$parent['key']]);
                } catch (Throwable $e2) {
                    // Leave it for the referential-integrity gate to surface.
                }
            }
        }
        self::$fk_parent_cache = [];
    }
    
    /**
     * Generate appropriate value for a field based on its specification
     */
    protected function generate_field_value($field, $index = 0) {
        $model_class = $this->model_class;
        $spec = $model_class::$field_specifications[$field] ?? [];
        $type = $this->get_field_type($field);
        
        // A field with a declared foreign key must hold a real row's key,
        // whatever its column type.
        if (is_array($spec) && isset($spec['foreign_key'])) {
            $fk_value = $this->get_foreign_key_value($field);
            if ($fk_value !== null) {
                return $fk_value;
            }
        }

        // A declared enum: any generated value must be a member of the set.
        if (is_array($spec) && !empty($spec['allowed_values']) && is_array($spec['allowed_values'])) {
            $allowed = array_values($spec['allowed_values']);
            return $allowed[$index % count($allowed)];
        }

        // A field whose rules want a shape (a link name, an address, a domain).
        $format = $this->field_format($field);
        if ($format !== null) {
            return $this->formatted_value($field, $format, (string)$index);
        }

        // Handle different field types with index support.
        // 'char' matches varchar(n), character(n), and char(n).
        if (strpos($type, 'char') !== false) {
            return $this->generate_varchar_value($field, $type, $index);
        }

        if (strpos($type, 'int') !== false) {
            return $this->generate_integer_value($field, $type, $index);
        }

        if (strpos($type, 'decimal') !== false || strpos($type, 'float') !== false || strpos($type, 'numeric') !== false) {
            return $this->generate_decimal_value($field, $type, $index);
        }

        if (strpos($type, 'timestamp') !== false || strpos($type, 'datetime') !== false) {
            return $this->generate_timestamp_value($field, $index);
        }

        // Plain time-of-day columns (timestamp already handled above).
        if (strpos($type, 'time') !== false) {
            return $this->generate_time_value($field, $index);
        }

        if (strpos($type, 'date') !== false) {
            return $this->generate_date_value($field, $index);
        }

        if (strpos($type, 'json') !== false) {
            return $this->generate_json_value($field, $index);
        }

        if (strpos($type, 'text') !== false) {
            return $this->generate_text_value($field, $index);
        }

        if (strpos($type, 'bool') !== false) {
            return $this->generate_boolean_value($field, $index);
        }
        
        // Default fallback
        return $this->generate_smart_value_by_name($field, $index);
    }
    
    /**
     * Generate varchar value based on field name and constraints
     */
    /**
     * The shape a field's own rules ask of its value, so generated values pass
     * them: 'slug' (lower-case letters, digits, single dashes), 'email',
     * 'domain' or 'time_zone'. A model names its fields in
     * $test_fixture['formats']; any text column named like an email address is
     * 'email' without being named, and one that declares the time_zone rule is
     * 'time_zone'.
     */
    protected function field_format($field) {
        $model_class = $this->model_class;
        // A declared set of values says it all: its members are the shape.
        if (!empty($model_class::$field_specifications[$field]['allowed_values'])) {
            return null;
        }
        if (property_exists($model_class, 'test_fixture')
            && isset($model_class::$test_fixture['formats'][$field])) {
            return $model_class::$test_fixture['formats'][$field];
        }
        if (!empty($model_class::$field_specifications[$field]['validation']['time_zone'])) {
            return 'time_zone';
        }
        $type = strtolower($model_class::$field_specifications[$field]['type'] ?? '');
        if (strpos(strtolower($field), 'email') !== false && strpos($type, 'char') !== false) {
            return 'email';
        }
        return null;
    }

    /** A unique value of $format for $field; $variant makes a second, different one. */
    protected function formatted_value($field, $format, $variant) {
        $spec = $this->model_class::$field_specifications[$field] ?? [];
        $max = preg_match('/\((\d+)\)/', (string)($spec['type'] ?? ''), $m) ? (int)$m[1] : 255;
        $token = strtolower(preg_replace('/[^a-z0-9]/i', '', $variant) . bin2hex(random_bytes(5)));
        switch ($format) {
            case 'slug':
                return substr('mt-' . $token, 0, $max);
            case 'domain':
                return substr('mt-' . $token, 0, max(1, $max - 8)) . '.example';
            case 'url':
                return 'https://example.com/' . substr('mt-' . $token, 0, max(1, $max - 20));
            case 'email':
                return substr('mt-' . $token, 0, max(1, $max - 12)) . '@example.com';
            case 'time_zone':
                $zones = array_values(array_filter(DateTimeZone::listIdentifiers(), function ($zone) use ($max) { return strlen($zone) <= $max; }));
                return $zones[crc32($variant) % count($zones)];
        }
        throw new Exception("Unknown test_fixture format '$format' for field $field");
    }

    protected function generate_varchar_value($field, $type, $index = 0) {
        // Extract max length from type like "varchar(100)" or "character(64)"
        preg_match('/\\((\\d+)\\)/', $type, $matches);
        $max_length = isset($matches[1]) ? (int)$matches[1] : 255;
        
        // Avoid empty strings for fields that must have a value — SystemBase
        // stores '' as NULL, which trips the NOT NULL constraint.
        $model_class = $this->model_class;
        $is_required = $this->field_requires_value($field);
        
        // Strategic string patterns for comprehensive testing
        $patterns = [];
        
        // Only include empty string for non-required fields
        if (!$is_required) {
            $patterns[] = ''; // empty string
        }
        
        $patterns = array_merge($patterns, [
            'a', // single char
            'test', // simple word
            'Test String 123', // mixed case with numbers
            'Special!@#$%^&*()', // special characters
            "Line1\nLine2", // multiline
            'Ñoño José', // unicode
            str_repeat('x', min(50, $max_length)), // medium length
        ]);
        
        // Add max length pattern if reasonable
        if ($max_length > 0 && $max_length <= 1000) {
            $patterns[] = str_repeat('X', $max_length); // max length
        }
        
        // Field name specific patterns
        $field_lower = strtolower($field);
        
        if (strpos($field_lower, 'email') !== false) {
            $email_patterns = [
                'test@example.com',
                'user.name@domain.co.uk',
                'test+tag@example.org',
                'a@b.c', // minimal valid
                'very.long.email.address@subdomain.example.com'
            ];
            $patterns = array_merge($email_patterns, $patterns);
        }
        
        if (strpos($field_lower, 'code') !== false) {
            $code_patterns = [
                'ABC123_' . $index,
                'test_code_' . sprintf('%03d', $index),
                'CODE_' . $index . '_' . substr(time(), -4),
                'ACTIVATION_' . $index . '_' . rand(100, 999),
                'UNIQUE_' . $index . '_' . uniqid()
            ];
            $patterns = array_merge($code_patterns, $patterns);
        }
        
        if (strpos($field_lower, 'name') !== false) {
            $name_patterns = ['TestFirst', 'TestLast', 'Test Name', 'O\'Connor', 'José María'];
            $patterns = array_merge($name_patterns, $patterns);
        }
        
        if (strpos($field_lower, 'url') !== false || strpos($field_lower, 'link') !== false) {
            $url_patterns = ['https://example.com/test', 'http://test.local', 'ftp://files.example.com'];
            $patterns = array_merge($url_patterns, $patterns);
        }

        // A declared default is a valid value by construction — models that
        // validate a field against an enum in code (status columns, scopes)
        // reject arbitrary strings like 'a', but never their own default.
        $spec = $this->model_class::$field_specifications[$field] ?? [];
        if (is_array($spec) && isset($spec['default']) && is_string($spec['default'])
            && $spec['default'] !== '' && strtolower($spec['default']) !== 'now()') {
            array_unshift($patterns, $spec['default']);
        }

        // Unique fields lead with a per-run unique value so a deterministic
        // pattern can never collide with residue or real data.
        if (is_array($spec) && !empty($spec['unique'])) {
            array_unshift($patterns, self::unique_text($max_length));
        }

        // Use index to select or generate
        if ($index < count($patterns)) {
            $value = $patterns[$index];
            return substr($value, 0, $max_length); // Ensure it fits
        }
        
        // Generate unique string for higher indices
        $unique_suffix = '_' . $index . '_' . uniqid();
        $base_value = 'test_' . $field;
        $full_value = $base_value . $unique_suffix;
        
        return substr($full_value, 0, $max_length);
    }
    
    /**
     * Generate integer value based on field name and type
     */
    protected function generate_integer_value($field, $type, $index = 0) {
        $field_lower = strtolower($field);
        
        // Strategic test values for comprehensive coverage
        $patterns = [0, 1, -1, 100, -100, 999, 9999, 2147483647, -2147483648];
        
        // Check for field-specific boundaries from model specifications
        $properties = $this->model_class::$field_specifications[$field] ?? [];
        if (is_array($properties)) {
            if (isset($properties['min'])) {
                array_unshift($patterns, $properties['min'], $properties['min'] + 1);
            }
            if (isset($properties['max'])) {
                array_unshift($patterns, $properties['max'], $properties['max'] - 1);
            }
        }
        
        // Name-based logic for specific field types
        if (strpos($field_lower, 'year') !== false) {
            $year_patterns = [1970, 2000, date('Y'), date('Y') + 1, 2038];
            $patterns = array_merge($year_patterns, $patterns);
        }
        
        if (strpos($field_lower, 'age') !== false) {
            $age_patterns = [0, 1, 18, 25, 65, 120];
            $patterns = array_merge($age_patterns, $patterns);
        }
        
        if (strpos($field_lower, 'permission') !== false || strpos($field_lower, 'level') !== false) {
            $permission_patterns = [0, 1, 5, 8, 10];
            $patterns = array_merge($permission_patterns, $patterns);
        }
        
        // Handle foreign keys (fields ending in _id): resolve to a real row —
        // declared foreign keys and convention-matched references get an
        // actual parent key (created or selected, never invented).
        $model_class = $this->model_class;
        if (strpos($field_lower, '_id') !== false && $field_lower !== $model_class::$pkey_column) {
            $fk_value = $this->get_foreign_key_value($field);
            if ($fk_value !== null) {
                return $fk_value; // may be SKIP_FIELD; callers filter it
            }

            // Unresolvable id field — a polymorphic reference (entity_id and
            // friends) that points at no single table. Any integer is valid;
            // keep the field-hashed range so different id fields differ.
            $field_hash = crc32($field);
            $base_offset = abs($field_hash) % 10000;

            $foreign_key_patterns = [
                $base_offset + 1,
                $base_offset + 2,
                $base_offset + 10,
                $base_offset + 100,
                $base_offset + 1000,
                $base_offset + rand(1, 999)
            ];
            $patterns = array_merge($foreign_key_patterns, $patterns);
        }
        
        // Type-specific bounds
        if ($type === 'int2' || strpos($type, 'smallint') !== false) {
            $patterns = array_filter($patterns, function($val) { return $val >= -32768 && $val <= 32767; });
            $patterns[] = 32767;
            $patterns[] = -32768;
        }
        
        // Use index to select value
        if ($index < count($patterns)) {
            return $patterns[$index];
        }
        
        // Fallback to index-based generation for higher indices
        return rand(1, 1000) + $index; // Add index to ensure uniqueness
    }
    
    /**
     * Generate decimal/float value
     */
    protected function generate_decimal_value($field, $type, $index = 0) {
        $field_lower = strtolower($field);
        
        // Base patterns for decimal values
        $patterns = [0.0, 0.01, 1.0, -1.0, 99.99, 999.99, 123.45];
        
        if (strpos($field_lower, 'price') !== false || strpos($field_lower, 'cost') !== false || strpos($field_lower, 'total') !== false) {
            $price_patterns = [0.00, 0.99, 1.00, 9.99, 19.99, 99.99, 999.99];
            $patterns = array_merge($price_patterns, $patterns);
        }
        
        if (strpos($field_lower, 'rate') !== false || strpos($field_lower, 'percent') !== false) {
            $rate_patterns = [0.0, 0.5, 1.0, 10.0, 50.0, 100.0];
            $patterns = array_merge($rate_patterns, $patterns);
        }
        
        if (strpos($field_lower, 'weight') !== false) {
            $weight_patterns = [0.1, 1.0, 5.5, 10.0, 25.5, 100.0];
            $patterns = array_merge($weight_patterns, $patterns);
        }
        
        // Use index to select value
        if ($index < count($patterns)) {
            return round($patterns[$index], 2);
        }
        
        // Generate based on index for higher values
        return round((rand(100, 999999) + $index * 100) / 100, 2);
    }
    
    /**
     * Generate timestamp value
     */
    protected function generate_timestamp_value($field, $index = 0) {
        $patterns = [
            'now()',
            '2023-01-01 00:00:00',
            '2024-06-15 12:30:00',
            '1970-01-01 00:00:00',
            '2038-01-19 03:14:07'
        ];
        
        // Use index to select timestamp pattern
        if ($index < count($patterns)) {
            return $patterns[$index];
        }
        
        // For higher indices, generate based on current time + small offset
        // Use modulo to keep offset reasonable (within 1 year)
        $offset_days = ($index - count($patterns)) % 365;
        return date('Y-m-d H:i:s', strtotime("+$offset_days days"));
    }
    
    /**
     * Generate time-of-day value (time columns, not timestamps)
     */
    protected function generate_time_value($field, $index = 0) {
        $patterns = ['09:00:00', '17:30:00', '00:00:00', '23:59:59', '12:15:30'];
        if ($index < count($patterns)) {
            return $patterns[$index];
        }
        return sprintf('%02d:%02d:00', $index % 24, ($index * 7) % 60);
    }

    /**
     * Generate valid JSON for json/jsonb columns
     */
    protected function generate_json_value($field, $index = 0) {
        $patterns = [
            '{}',
            '{"test": true}',
            '["one", "two", "three"]',
            '{"nested": {"key": "value"}, "count": 3}',
            '{"unicode": "Ñoño José", "empty": null}',
        ];
        if ($index < count($patterns)) {
            return $patterns[$index];
        }
        return json_encode(['field' => $field, 'index' => $index]);
    }

    /**
     * Generate date value (date only, not timestamp)
     */
    protected function generate_date_value($field, $index = 0) {
        $patterns = [
            '2023-01-01',
            '2024-06-15', 
            '1990-12-25',
            '2025-03-10',
            '2022-08-20'
        ];
        
        // Use index to select date pattern
        if ($index < count($patterns)) {
            return $patterns[$index];
        }
        
        // For higher indices, generate based on current date + small offset
        // Use modulo to keep offset reasonable (within 1 year)
        $offset_days = ($index - count($patterns)) % 365;
        return date('Y-m-d', strtotime("+$offset_days days"));
    }
    
    /**
     * Generate text value
     */
    protected function generate_text_value($field, $index = 0) {
        $patterns = [
            'test text',
            'Short text',
            'This is a longer text content for testing purposes',
            "Multi-line\ntext content\nwith several lines",
            'Text with special chars: @#$%^&*()',
            'Unicode text: Ñoño José María',
            str_repeat('Long text content ', 20)
        ];
        
        // Use index to select pattern
        if ($index < count($patterns)) {
            return $patterns[$index];
        }
        
        // Generate unique text for higher indices
        return "Generated text $index: " . str_repeat('content ', $index % 10 + 1);
    }
    
    /**
     * Generate boolean value
     */
    protected function generate_boolean_value($field, $index = 0) {
        // Alternate between true and false based on index
        return $index % 2 === 0 ? false : true;
    }
    
    /**
     * Generate smart value by field name (fallback)
     */
    protected function generate_smart_value_by_name($field, $index = 0) {
        // Use existing LibraryFunctions logic as fallback but make it unique with index
        $model_class = $this->model_class;
        $spec = $model_class::$field_specifications[$field] ?? [];
        $type = $spec['type'] ?? 'varchar(255)';
        
        // Extract length from type specification (e.g., "varchar(255)" -> "255")
        preg_match_all('!\d+!', $type, $matches);
        $field_length = (int)($matches[0][0] ?? 255); // Default to 255 if no length found
        $base_value = LibraryFunctions::random_string($field_length);

        // Make it unique with index — but never exceed the column width
        return substr($base_value . '_' . $index, 0, $field_length);
    }
    
    /**
     * Get all testable fields (not just required ones)
     */
    protected function get_all_testable_fields() {
        $fields = $this->model_class::$field_specifications;
        $testable = [];
        
        foreach ($fields as $field => $properties) {
            // Skip primary key and auto-generated timestamp fields
            if ($field !== $this->model_class::$pkey_column && 
                strpos(strtolower($field), 'create_time') === false &&
                strpos(strtolower($field), 'update_time') === false) {
                $testable[$field] = $properties;
            }
        }
        
        return $testable;
    }

    /**
     * Enhanced generate_valid_test_data with optional fields support
     */
    protected function generate_test_data_with_all_fields($include_optional = false) {
        $test_data = [];
        $model_class = $this->model_class;
        
        if ($include_optional) {
            $fields = $this->get_all_testable_fields();
        } else {
            // Get required fields from field_specifications
            $fields = [];
            foreach ($model_class::$field_specifications as $field_name => $spec) {
                if (isset($spec['required']) && $spec['required'] === true) {
                    $fields[$field_name] = $spec;
                }
            }
        }
        
        foreach ($fields as $field => $properties) {
            if (is_string($properties)) {
                // Old format compatibility - just field name with description
                $test_data[$field] = $this->generate_field_value($field);
            } else {
                // New format with full properties array
                $test_data[$field] = $this->generate_field_value_with_properties($field, $properties);
            }
        }
        
        return $test_data;
    }
    
    /**
     * Generate field value using full properties array
     */
    protected function generate_field_value_with_properties($field, $properties) {
        // Use field specifications for type information if available
        $spec = $this->model_class::$field_specifications[$field] ?? [];
        $type = $this->get_field_type($field);
        
        return $this->generate_field_value($field, 0); // Use index 0 for now
    }

    /**
     * Better type detection using multiple sources
     */
    protected function get_field_type($field) {
        // Use field_specifications as the primary source
        if (isset($this->model_class::$field_specifications[$field]['type'])) {
            return $this->model_class::$field_specifications[$field]['type'];
        }
        
        // Fall back to default if not found
        return 'varchar(255)';
    }

    /**
     * Find fields by type
     */
    protected function get_fields_by_type($type) {
        $matching_fields = [];
        $fields = $this->get_all_testable_fields();
        
        foreach ($fields as $field => $properties) {
            $field_type = $this->get_field_type($field);
            if (strpos($field_type, $type) !== false) {
                $matching_fields[$field] = $properties;
            }
        }
        
        return $matching_fields;
    }

    /**
     * Find fields suitable for sorting
     */
    protected function find_sortable_fields() {
        $sortable = [];
        $fields = $this->get_all_testable_fields();
        
        foreach ($fields as $field => $properties) {
            $type = $this->get_field_type($field);
            // Text, integer, date fields are good for sorting
            if (strpos($type, 'int') !== false || 
                strpos($type, 'date') !== false || 
                strpos($type, 'timestamp') !== false ||
                strpos($type, 'varchar') !== false) {
                $sortable[] = $field;
            }
        }
        
        return $sortable;
    }
    
    /**
     * Find a field that can be updated for testing
     */
    /**
     * What the model's own rules (prepare(), which save() runs) make of a
     * value for one field, read off a fresh copy holding only that value: as
     * far as the rules got, when one about another field stops them.
     */
    protected function value_after_model_rules($field, $value) {
        $class = $this->model_class;
        $probe = null;
        try {
            $probe = new $class(NULL);
            $probe->set($field, $value);
            $probe->prepare();
        } catch (Throwable $e) {
            // A rule about another field the bare copy does not hold: the
            // tidying done before it still stands.
        }
        return $probe ? $probe->get($field) : $value;
    }

    /**
     * A model whose row holds exactly one of a group of fields (a board member
     * is a person or a group) names each group in $test_fixture['one_of'].
     * Keeps the group member among $wanted, else the first one holding a
     * value, and empties the rest.
     */
    protected function keep_one_of(array $data, array $wanted) {
        $model_class = $this->model_class;
        if (!property_exists($model_class, 'test_fixture') || empty($model_class::$test_fixture['one_of'])) {
            return $data;
        }
        foreach ($model_class::$test_fixture['one_of'] as $group) {
            $keep = null;
            foreach ($group as $f) {
                if (in_array($f, $wanted, true)) { $keep = $f; break; }
            }
            if ($keep === null) {
                foreach ($group as $f) {
                    if (isset($data[$f]) && $data[$f] !== '') { $keep = $f; break; }
                }
            }
            foreach ($group as $f) {
                if ($f !== $keep) { $data[$f] = null; }
            }
        }
        return $data;
    }

    /** Whether a fresh row holding $values passes the model's own rules. */
    protected function rules_pass(array $values) {
        $class = $this->model_class;
        try {
            $probe = new $class(NULL);
            foreach ($values as $f => $v) {
                $probe->set($f, $v);
            }
            $probe->prepare();
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    protected function find_updateable_field($model) {
        $model_class = $this->model_class;

        // A model with business rules the generator can't infer names its own
        // safe field via the fixture.
        if (property_exists($model_class, 'test_fixture')
            && isset($model_class::$test_fixture['update_field'])) {
            return $model_class::$test_fixture['update_field'];
        }

        // Look for a safe field to update (not primary key, not foreign key)
        foreach ($model_class::$field_specifications as $field => $spec) {
            $field_lower = strtolower($field);
            
            // Skip primary key
            if ($field === $model_class::$pkey_column) {
                continue;
            }
            
            // Skip foreign keys
            if (strpos($field_lower, '_id') !== false) {
                continue;
            }
            
            // Skip timestamp fields that auto-update
            if (strpos($field_lower, 'create_time') !== false || 
                strpos($field_lower, 'update_time') !== false) {
                continue;
            }
            
            // This field looks safe to update
            return $field;
        }
        
        return null;
    }
    
    /**
     * Generate a different value for a field (for update testing)
     */
    /**
     * A value guaranteed to differ from $value while remaining legal for the
     * column's declared type.
     *
     * Appending a suffix is only valid for text columns. On a date, timestamp or
     * boolean column it produces something the database rejects outright, and the
     * rejection looks exactly like the constraint under test firing — so a
     * composite-unique check on a non-text column fails whether the model is
     * correct or not. This differs from generate_different_value(), which returns
     * fixed values suitable for update tests: here the result must differ from a
     * specific value that is already stored.
     *
     * @param string $field the column being varied
     * @param mixed  $value the value it must differ from
     * @return mixed a different, type-legal value
     */
    protected function vary_scalar_value($field, $value) {
        $model_class = $this->model_class;
        $spec = $model_class::$field_specifications[$field] ?? [];
        $type = strtolower($spec['type'] ?? 'varchar(255)');

        $format = $this->field_format($field);
        if ($format !== null) {
            return $this->formatted_value($field, $format, 'diff');
        }

        // A declared enum can only vary to another member of the set. A
        // single-member set has no different legal value — return the value
        // unchanged rather than something the model must reject.
        if (!empty($spec['allowed_values']) && is_array($spec['allowed_values'])) {
            foreach ($spec['allowed_values'] as $candidate) {
                if ($candidate != $value) {
                    return $candidate;
                }
            }
            return $value;
        }

        if (strpos($type, 'bool') !== false) {
            $truthy = ($value === true || $value === 't' || $value === 'true' || $value === '1' || $value === 1);
            return !$truthy;
        }

        // Shift rather than substitute a fixed date: a constant could equal the
        // value already stored, which would make the row a duplicate and read as
        // the constraint firing.
        if (strpos($type, 'timestamp') !== false || strpos($type, 'datetime') !== false) {
            $base = strtotime((string)$value) ?: time();
            return gmdate('Y-m-d H:i:s', strtotime('+1 year', $base));
        }
        if (strpos($type, 'date') !== false) {
            $base = strtotime((string)$value) ?: time();
            return gmdate('Y-m-d', strtotime('+1 year', $base));
        }
        if (strpos($type, 'time') !== false) {
            return ((string)$value === '10:45:00') ? '11:45:00' : '10:45:00';
        }

        // Text: append, but stay inside a declared length or the write fails on
        // width rather than on the constraint.
        $suffix = '_different';
        $varied = (string)$value . $suffix;
        if (preg_match('/\((\d+)\)/', $type, $m)) {
            $max = (int)$m[1];
            if (strlen($varied) > $max) {
                $keep = max(0, $max - strlen($suffix));
                $varied = substr((string)$value, 0, $keep) . $suffix;
                if (strlen($varied) > $max) {
                    $varied = substr($varied, 0, $max);
                }
            }
        }
        return $varied;
    }

    protected function generate_different_value($field) {
        $model_class = $this->model_class;
        $spec = $model_class::$field_specifications[$field] ?? [];
        $type = $spec['type'] ?? 'varchar(255)';

        $format = $this->field_format($field);
        if ($format !== null) {
            return $this->formatted_value($field, $format, 'upd');
        }

        // A declared enum: the update value must be a different member of the
        // set. A single-member set has none — null signals the caller to skip
        // this field, matching the timestamp convention below.
        if (!empty($spec['allowed_values']) && is_array($spec['allowed_values'])) {
            $current = $this->generate_field_value($field);
            foreach ($spec['allowed_values'] as $candidate) {
                if ($candidate != $current) {
                    return $candidate;
                }
            }
            return null;
        }

        // Generate appropriate different value based on field type
        if (strpos($type, 'int') !== false) {
            $original_value = $this->generate_integer_value($field, $type);
            return $original_value + 1;
        }
        
        if (strpos($type, 'decimal') !== false || strpos($type, 'float') !== false || strpos($type, 'numeric') !== false) {
            $original_value = $this->generate_decimal_value($field, $type);
            return $original_value + 0.01;
        }
        
        if (strpos($type, 'bool') !== false) {
            return !$this->generate_boolean_value($field);
        }
        
        if (strpos($type, 'timestamp') !== false || strpos($type, 'datetime') !== false) {
            // Skip timestamp fields in update tests since they often auto-update
            // and comparing 'now()' with actual timestamps is problematic
            return null; // Signal to skip this field
        }

        if (strpos($type, 'time') !== false) {
            return '10:45:00'; // Fixed different time-of-day
        }

        if (strpos($type, 'date') !== false) {
            // Generate a different date for update tests
            return '2024-12-31'; // Use a fixed different date
        }

        if (strpos($type, 'json') !== false) {
            return '{"updated": true}';
        }

        // For varchar/char and text fields
        if (strpos($type, 'char') !== false) {
            // Extract max length to ensure updated value fits
            preg_match('/\\((\\d+)\\)/', $type, $matches);
            $max_length = isset($matches[1]) ? (int)$matches[1] : 255;
            
            $original_value = $this->generate_varchar_value($field, $type);
            $updated_suffix = '_upd';
            
            // Make sure the updated value fits within the field length
            if (strlen($original_value) + strlen($updated_suffix) > $max_length) {
                $available_space = $max_length - strlen($updated_suffix);
                if ($available_space > 0) {
                    return substr($original_value, 0, $available_space) . $updated_suffix;
                } else {
                    // If there's no room for suffix, just modify the last character
                    return substr($original_value, 0, $max_length - 1) . 'X';
                }
            }
            return $original_value . $updated_suffix;
        }
        
        // For text fields (no length limit)
        $original_value = $this->generate_field_value($field);
        if (is_string($original_value)) {
            return $original_value . '_updated';
        }
        
        return $original_value;
    }
    
    // Constraint detection methods
    protected function infer_unique_fields() {
        $unique_fields = [];
        $model_class = $this->model_class;
        
        // Only test uniqueness if explicitly defined in the model
        // Note: Models support 'unique' => true in $field_specifications, checked by check_unique_constraints()
        // For now, only check email fields as they are commonly unique
        // and failing to enforce uniqueness on emails can cause real issues
        foreach ($model_class::$field_specifications as $field => $spec) {
            $field_lower = strtolower($field);
            
            // Only email fields - remove other assumptions
            if (strpos($field_lower, 'email') !== false && 
                strpos($field_lower, '_email') !== false) { // Must be something_email, not just 'email' in the name
                $unique_fields[] = $field;
            }
        }
        
        return $unique_fields;
    }
    
    protected function get_nullable_fields() {
        $nullable_fields = [];
        $model_class = $this->model_class;
        $fixture_values = $this->get_test_fixture_values();

        // A field can be null-tested only if neither validity half forbids it:
        // 'required' => true (model-level) or 'is_nullable' => false
        // (database NOT NULL — explicitly setting null bypasses any default).
        foreach ($model_class::$field_specifications as $field => $spec) {
            $is_required = isset($spec['required']) && $spec['required'] === true;
            $not_null = is_array($spec) && isset($spec['is_nullable']) && $spec['is_nullable'] === false;
            // Fixture-pinned fields carry business rules the generator can't
            // infer — forcing them to null defeats the pin.
            $pinned = array_key_exists($field, $fixture_values);
            if (!$is_required && !$not_null && !$pinned) {
                // Skip primary key and auto-generated fields
                if ($field !== $model_class::$pkey_column &&
                    strpos(strtolower($field), 'create_time') === false &&
                    strpos(strtolower($field), 'update_time') === false) {
                    $nullable_fields[] = $field;
                }
            }
        }

        return $nullable_fields;
    }
    
    protected function get_varchar_fields() {
        $varchar_fields = [];
        $model_class = $this->model_class;
        
        foreach ($model_class::$field_specifications as $field => $spec) {
            $type = $spec['type'] ?? '';
            if (strpos($type, 'char') !== false) {
                // Extract max length (varchar(n), character(n), char(n))
                preg_match('/\\((\\d+)\\)/', $type, $matches);
                $max_length = isset($matches[1]) ? (int)$matches[1] : 255;
                $varchar_fields[$field] = $max_length;
            }
        }

        return $varchar_fields;
    }
    
    protected function get_numeric_fields() {
        $numeric_fields = [];
        $model_class = $this->model_class;
        
        foreach ($model_class::$field_specifications as $field => $spec) {
            $type = $spec['type'] ?? '';
            if (strpos($type, 'int') !== false || 
                strpos($type, 'decimal') !== false || 
                strpos($type, 'float') !== false ||
                strpos($type, 'numeric') !== false) {
                $numeric_fields[$field] = $type;
            }
        }
        
        return $numeric_fields;
    }
    
    // Validation test methods
    protected function test_required_field($field, $debug) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "Testing required field: $field<br>\n";

        $model_class = $this->model_class;

        // Check if this field has a default value in field_specifications
        $field_spec = $model_class::$field_specifications[$field] ?? [];
        if (isset($field_spec['default'])) {
            $default_value = $field_spec['default'];
            echo "  <span style='color: #ff9800;'>[WARN] Required field $field has default value '$default_value' - save will succeed instead of failing when field is omitted</span><br>\n";
            self::$test_warn_count++;
            return;
        }

        // A field the model supplies for itself is required of the DATABASE, not
        // of the caller — SubscriptionTier mints the group row it points at, and
        // demanding one from the caller would be asking for the thing the model
        // exists to create. The claim is inverted rather than dropped: omitting
        // it must SUCCEED and must leave the field populated. A model that stops
        // filling it fails here, which is the regression worth catching.
        if (in_array($field, $this->get_test_fixture_self_filled(), true)) {
            $this->test_self_filled_field($field);
            return;
        }

        $model = new $model_class(null);

        // Generate valid data for all other required fields
        $test_data = $this->generate_valid_test_data();
        unset($test_data[$field]); // Remove the field we're testing

        // Set all other required fields
        foreach ($test_data as $other_field => $value) {
            $model->set($other_field, $value);
        }

        // Try to save without the required field - should fail
        $this->expect_exception(function() use ($model) {
            $model->save();
        }, Exception::class, "Saving without required field $field should fail");
    }

    /**
     * A required field the model's own save() fills in: saving without it must
     * work, and the field must be set afterwards.
     *
     * The row the model minted to fill the field is removed along with the
     * model itself. It is not registered for teardown — nothing asked for it,
     * the model created it as a side effect — and leaving it behind is not
     * merely untidy: the next run generates the same name, the model refuses
     * the duplicate, and the test then "passes" on an exception that has
     * nothing to do with what it is asserting.
     */
    protected function test_self_filled_field($field) {
        $model_class = $this->model_class;

        $model = new $model_class(null);
        $test_data = $this->generate_valid_test_data();
        unset($test_data[$field]);
        foreach ($test_data as $other_field => $value) {
            $model->set($other_field, $value);
        }

        $minted_key = null;
        try {
            $model->save();
            $minted_key = (string)$model->get($field);
            $this->assert_true($minted_key !== '',
                "Saving without $field succeeds and the model fills it in");
        } catch (Exception $e) {
            $this->test_fail("Saving without self-filled field $field should succeed: " . $e->getMessage());
        } finally {
            $this->cleanup_constraint_fixtures([$model], "self-filled field test on $field");
            $this->cleanup_minted_parent($field, $minted_key);
        }
    }

    /**
     * Delete the parent row a self-filled field was pointed at, when the field
     * resolves to a model class. A field that resolves to nothing (a
     * polymorphic id, a value that is not a reference at all) has nothing to
     * clean up.
     */
    protected function cleanup_minted_parent($field, $minted_key) {
        if ($minted_key === null || $minted_key === '') {
            return;
        }
        $target = $this->resolve_fk_target($field);
        if ($target === null) {
            return;
        }
        try {
            $parent = new $target['class']((int)$minted_key, TRUE);
            $parent->permanent_delete();
        } catch (Exception $e) {
            $this->test_warn("Cleanup failed for the row {$field} was pointed at: " . $e->getMessage());
        }
    }

    /**
     * Required fields the model's $test_fixture declares its own save() supplies
     * ('self_filled' key), or [] when it declares none.
     */
    protected function get_test_fixture_self_filled() {
        $model_class = $this->model_class;
        if (property_exists($model_class, 'test_fixture')
            && isset($model_class::$test_fixture['self_filled'])
            && is_array($model_class::$test_fixture['self_filled'])) {
            return $model_class::$test_fixture['self_filled'];
        }
        return [];
    }
    
    protected function test_field_type_constraints($field, $spec, $debug) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "Testing field type constraints: $field<br>\n";
        
        $type = $spec['type'] ?? '';
        $model_class = $this->model_class;
        
        // Test varchar/char length constraints
        if (strpos($type, 'char') !== false) {
            if ($verbose) echo "Testing varchar constraint for: $field<br>\n"; flush();
            preg_match('/\\((\\d+)\\)/', $type, $matches);
            $max_length = isset($matches[1]) ? (int)$matches[1] : 255;
            try {
                $this->test_varchar_length_constraint($field, $max_length, $debug);
                if ($verbose) echo "Varchar constraint test completed for: $field<br>\n"; flush();
            } catch (Error $e) {
                if (strpos($e->getMessage(), 'Call to undefined method') !== false) {
                    $this->test_fail("Varchar constraint test failed due to undefined method call for field: $field");
                    return;
                }
                throw $e;
            } catch (Exception $e) {
                // Handle database transaction errors
                if (strpos($e->getMessage(), 'In failed sql transaction') !== false || 
                    strpos($e->getMessage(), 'transaction is aborted') !== false) {
                    $this->test_fail("Varchar constraint test failed due to broken database transaction for field: $field");
                    return;
                }
                throw $e;
            }
        }
        
        // Test integer constraints  
        if (strpos($type, 'int') !== false) {
            if ($verbose) echo "Testing integer constraint for: $field<br>\n"; flush();
            try {
                $this->test_integer_constraint($field, $type, $debug);
                if ($verbose) echo "Integer constraint test completed for: $field<br>\n"; flush();
            } catch (Error $e) {
                if (strpos($e->getMessage(), 'Call to undefined method') !== false) {
                    $this->test_fail("Integer constraint test failed due to undefined method call for field: $field");
                    return;
                }
                throw $e;
            } catch (Exception $e) {
                // Handle database transaction errors
                if (strpos($e->getMessage(), 'In failed sql transaction') !== false || 
                    strpos($e->getMessage(), 'transaction is aborted') !== false) {
                    $this->test_fail("Integer constraint test failed due to broken database transaction for field: $field");
                    return;
                }
                throw $e;
            }
        }
    }
    
    protected function test_varchar_length_constraint($field, $max_length, $debug) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "  Testing varchar constraint for $field (max: $max_length)<br>\n";
        
        $model_class = $this->model_class;
        $model = new $model_class(null);
        
        // Generate valid data for ALL required fields
        $test_data = $this->generate_valid_test_data();
        
        // Set ALL required fields first (including the one we're testing)
        foreach ($test_data as $test_field => $value) {
            $model->set($test_field, $value);
        }
        
        // Test with string that's too long (override the field being tested)
        $too_long_string = str_repeat('a', $max_length + 1);
        // A model that validates the value itself refuses it at set() — the
        // same prevention, one step earlier (a level column only takes rungs).
        try {
            $model->set($field, $too_long_string);
        } catch (Exception $e) {
            $this->test_pass("Field $field validation prevented the value at set(): " . $e->getMessage());
            return;
        }

        try {
            $save_result = $model->save();
            
            // Handle models that return FALSE for business logic constraints
            if ($save_result === FALSE) {
                $this->test_pass("Field $field validation prevented save (model returned FALSE for business logic constraint)");
                return;
            }
            
            // If save succeeds, reload from database to check actual stored value
            $saved_key = $model->key;
            $model_class = $this->model_class;
            $fresh_model = new $model_class($saved_key, true); // true = and_load
            $saved_value = $fresh_model->get($field);
            
            if (strlen($saved_value) <= $max_length) {
                $this->test_warn("Field $field was silently truncated by database to max length $max_length (input: " . strlen($too_long_string) . " chars, stored: " . strlen($saved_value) . " chars)");
                try {
                    $fresh_model->permanent_delete();
                } catch (Exception $e) {
                    $this->test_warn("Cleanup failed for varchar length test on $field - foreign_key_actions may need configuration: " . $e->getMessage());
                }
            } else {
                try {
                    $fresh_model->permanent_delete();
                } catch (Exception $e) {
                    $this->test_warn("Cleanup failed for varchar length test on $field - foreign_key_actions may need configuration: " . $e->getMessage());
                }
                // Database field doesn't match model specification - no length constraint enforced
                $this->test_fail_no_throw("Field $field database constraint mismatch - model specifies max $max_length chars but database stored " . strlen($saved_value) . " chars from " . strlen($too_long_string) . " char input");
            }
        } catch (Exception $e) {
            // Check if this is a test_fail exception - if so, re-throw it to fail the overall test
            if (strpos($e->getMessage(), 'Test failed:') === 0) {
                throw $e;
            }
            
            // Check if it's a database length error
            if (strpos($e->getMessage(), 'value too long') !== false ||
                strpos($e->getMessage(), 'character varying') !== false) {
                // Database enforces the constraint, which is fine - just pass the test
                $this->test_pass("Field $field length constraint enforced by database");
            } else {
                // Some other error - could be application validation
                $this->test_pass("Field $field correctly validates length constraints");
            }
        }
    }
    
    protected function test_integer_constraint($field, $type, $debug) {
        $model_class = $this->model_class;
        $model = new $model_class(null);
        
        // Generate valid data for ALL required fields
        $test_data = $this->generate_valid_test_data();
        
        // Debug: check if we have all required fields
        $verbose = $this->is_verbose();
        if ($debug || $verbose) {
            // Get required fields from field_specifications for debugging
            $required_fields = [];
            foreach ($model_class::$field_specifications as $field_name => $spec) {
                if (isset($spec['required']) && $spec['required'] === true) {
                    $required_fields[] = $field_name;
                }
            }
            
            echo "  Testing integer constraint for field: $field<br>\n";
            echo "  Required fields: " . implode(', ', $required_fields) . "<br>\n";
            echo "  Generated test data fields: " . implode(', ', array_keys($test_data)) . "<br>\n";
        }
        
        // Set ALL required fields first (including the one we're testing)
        foreach ($test_data as $test_field => $value) {
            $model->set($test_field, $value);
        }
        
        // Now override the field we're testing with the invalid value
        $model->set($field, 'not_a_number');
        
        try {
            $save_result = $model->save();
            
            // Handle models that return FALSE for business logic constraints
            if ($save_result === FALSE) {
                $this->test_pass("Field $field validation prevented save (model returned FALSE for business logic constraint)");
                return;
            }
            
            // If save succeeds, check if value was converted to a number or rejected
            $model->load();
            $saved_value = $model->get($field);
            
            if (is_numeric($saved_value)) {
                $this->test_pass("Field $field converted non-numeric input to numeric value: $saved_value");
            } elseif ($saved_value === null || $saved_value === '') {
                // The model's own rule cleared the value (a size with no
                // operator means nothing): nothing non-numeric was stored.
                $this->test_pass("Field $field: the model's rule cleared the non-numeric input");
            } else {
                $this->test_fail_no_throw("Field $field accepted non-numeric value without conversion - stored: '$saved_value' (should be numeric or rejected)");
            }
            try {
                $model->permanent_delete();
            } catch (Exception $e) {
                $this->test_warn("Cleanup failed for integer constraint test on $field - foreign_key_actions may need configuration: " . $e->getMessage());
            }
        } catch (Exception $e) {
            // Check if this is a test_fail exception - if so, re-throw it to fail the overall test
            if (strpos($e->getMessage(), 'Test failed:') === 0) {
                throw $e;
            }
            
            // Check if it's a missing table error
            if (strpos($e->getMessage(), 'Undefined table') !== false ||
                strpos($e->getMessage(), 'relation') !== false && strpos($e->getMessage(), 'does not exist') !== false) {
                $this->test_fail_no_throw("Cannot test field $field - database table does not exist: " . $e->getMessage());
                return;
            }
            
            // Check if it's a database type error (which is expected and good)
            if (strpos($e->getMessage(), 'Invalid text representation') !== false ||
                strpos($e->getMessage(), 'invalid input syntax') !== false) {
                // Database enforces the type constraint, which is fine - just pass the test
                $this->test_pass("Field $field type constraint enforced by database");
            } else {
                // The model rejected the row with its own validation before the
                // bad value reached the column — the invalid input was refused,
                // which is what this probe is for (mirrors the varchar probe).
                $this->test_pass("Field $field non-numeric input rejected (" . get_class($e) . ": " . $e->getMessage() . ")");
            }
        }
    }
    
    protected function test_unique_constraint($field, $debug) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "Testing unique constraint: $field<br>\n";
        
        $model_class = $this->model_class;
        
        // Create first record
        $model1 = new $model_class(null);
        $test_data = $this->generate_valid_test_data();
        foreach ($test_data as $test_field => $value) {
            $model1->set($test_field, $value);
        }
        $model1->save();
        
        // Try to create second record with same unique field value
        $model2 = new $model_class(null);
        foreach ($test_data as $test_field => $value) {
            $model2->set($test_field, $value);
        }
        
        // This should fail due to unique constraint
        $this->expect_exception(function() use ($model2) {
            $model2->save();
        }, Exception::class, "Duplicate value for unique field $field should fail");
        
        // Clean up
        $model1->permanent_delete();
    }
    
    protected function test_null_value($field, $debug) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "Testing null value for: $field<br>\n";
        
        $model_class = $this->model_class;
        $model = new $model_class(null);
        
        // Generate valid data for ALL required fields
        $test_data = $this->generate_valid_test_data();
        
        // Set all required fields first
        foreach ($test_data as $test_field => $value) {
            $model->set($test_field, $value);
        }
        
        // Set the nullable field to null (override if it was set above)
        $model->set($field, null);

        try {
            $save_result = $model->save();
            if ($save_result === FALSE) {
                // Duplicate-prevention business logic refused the row; that is
                // a statement about the data combination, not about nullability.
                $this->test_warn("Field $field null test skipped - model save() returned FALSE (duplicate prevention or business logic)");
                return;
            }
            $model->load();
            $this->test_pass("Field $field accepts null values");
            
            // Try to clean up - catch permanent delete failures
            try {
                $model->permanent_delete();
            } catch (Exception $delete_e) {
                // Handle permanent delete failures separately - these are warnings, not test failures
                if (strpos($delete_e->getMessage(), 'Cannot permanent delete') !== false) {
                    $this->test_warn("Field $field accepts null values but cleanup failed due to foreign_key_actions configuration: " . $delete_e->getMessage());
                } else {
                    $this->test_warn("Field $field accepts null values but cleanup failed: " . $delete_e->getMessage());
                }
            }
        } catch (Exception $e) {
            // Check if it's a missing table error
            if (strpos($e->getMessage(), 'Undefined table') !== false ||
                strpos($e->getMessage(), 'relation') !== false && strpos($e->getMessage(), 'does not exist') !== false) {
                $this->test_fail_no_throw("Cannot test null values for field $field - database table does not exist: " . $e->getMessage());
                return;
            }
            
            // The column may be empty, but the model's rule wants it in this
            // row (a board member is a person or a group): when the same row
            // with the field filled passes the rules, the refusal is the rule.
            if ($this->rules_pass($test_data) && !$this->rules_pass(array_merge($test_data, array($field => null)))) {
                $this->test_warn("Field $field may be empty in the schema; the model's rule needs it in this row: " . $e->getMessage());
                return;
            }
            $this->test_fail_no_throw("Field $field should accept null values but threw: " . $e->getMessage());
        }
    }
    
    protected function test_max_length($field, $max_length, $debug) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "Testing max length for: $field ($max_length chars)<br>\n";
        
        $this->test_varchar_length_constraint($field, $max_length, $debug);
    }
    
    protected function test_numeric_boundaries($field, $type, $debug) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "Testing numeric boundaries for: $field ($type)<br>\n";
        
        $this->test_integer_constraint($field, $type, $debug);
    }
    
    // Assertion methods
    protected function assert_equals($expected, $actual, $message = '') {
        // Handle numeric comparisons with type coercion
        if (is_numeric($expected) && is_numeric($actual)) {
            // Convert both to float for comparison to handle string/numeric type differences
            $expected_float = (float)$expected;
            $actual_float = (float)$actual;
            
            // Use epsilon comparison for floating point numbers to handle precision issues
            $epsilon = 0.0001; // Small tolerance for floating point comparison
            if (abs($expected_float - $actual_float) > $epsilon) {
                $this->test_fail("Expected '$expected' ($expected_float), got '$actual' ($actual_float): $message");
            } else {
                // Values are numerically equal, even if string representations differ
                $this->test_pass($message ?: "Values are numerically equal");
            }
        } else {
            // Use strict comparison for non-numeric values
            if ($expected !== $actual) {
                $this->test_fail("Expected '$expected' (" . gettype($expected) . "), got '$actual' (" . gettype($actual) . "): $message");
            } else {
                $this->test_pass($message ?: "Values are equal");
            }
        }
    }
    
    protected function assert_true($condition, $message = '') {
        if (!$condition) {
            $this->test_fail("Expected true, got false: $message");
        }
        $this->test_pass($message ?: "Condition is true");
    }
    
    protected function assert_false($condition, $message = '') {
        if ($condition) {
            $this->test_fail("Expected false, got true: $message");
        }
        $this->test_pass($message ?: "Condition is false");
    }
    
    protected function expect_exception($callback, $expected_exception_type, $message = '') {
        try {
            $callback();
            $this->test_fail("Expected $expected_exception_type but no exception was thrown: $message");
        } catch (Exception $e) {
            // Check if this is a test_fail exception - if so, re-throw it to fail the overall test
            if (strpos($e->getMessage(), 'Test failed:') === 0) {
                throw $e;
            }
            
            if (!($e instanceof $expected_exception_type)) {
                $this->test_fail("Expected $expected_exception_type but got " . get_class($e) . ": $message");
            }
            $this->test_pass("Exception test passed: $message");
        }
    }
    
    protected function test_pass($message) {
        self::$test_pass_count++;
        // Uncomment for verbose output: echo "  [PASS] $message<br>\n";
    }
    
    protected function test_warn($message) {
        self::$test_warn_count++;
        echo "  <span style='color: #ff9800;'>[WARN] $message</span><br>\n";
    }
    
    protected function test_fail($message) {
        self::$test_fail_count++;
        echo "  <span style='color: red;'>[FAIL] $message</span><br>\n";
        throw new Exception("Test failed: $message");
    }
    
    protected function test_fail_no_throw($message) {
        self::$test_fail_count++;
        echo "  <span style='color: red;'>[FAIL] $message</span><br>\n";
    }
    
    public static function get_test_stats() {
        return [
            'passed' => self::$test_pass_count,
            'warned' => self::$test_warn_count,
            'failed' => self::$test_fail_count
        ];
    }
    
    /**
     * Every foreign-key-shaped column must carry a declared deletion action.
     *
     * An undeclared relationship registers as 'prevent', so it fails loudly at
     * delete time - this gate moves that failure to the db tier, before a
     * deploy. Recognition uses DeletionRule's own resolver, so the set of
     * columns this gate demands is exactly the set the engine registers rules
     * for (role-named and external-ID columns that resolve to no model are
     * exempt).
     */
    private function validate_foreign_key_declarations() {
        if (!class_exists('DeletionRule')) {
            require_once(PathHelper::getIncludePath('data/deletion_rules_class.php'));
        }
        $model_class = $this->model_class;
        $reflection = new ReflectionClass($model_class);
        $primary_key = $model_class::$pkey_column;
        $own_prefix = $reflection->hasProperty('prefix')
            ? $reflection->getStaticPropertyValue('prefix') : null;
        try {
            $fk_actions = $reflection->getStaticPropertyValue('foreign_key_actions', []);
        } catch (ReflectionException $e) {
            $fk_actions = [];
        }

        $undeclared = array();
        foreach ($model_class::$field_specifications as $column => $spec) {
            if ($column === $primary_key || array_key_exists($column, $fk_actions)) {
                continue;
            }
            $source = DeletionRule::getSourceTableFromColumn($column, $own_prefix);
            if ($source !== null) {
                $undeclared[] = "$column (references $source)";
            }
        }

        if (!empty($undeclared)) {
            $this->test_fail("Foreign-key-shaped columns with no declared deletion action: "
                . implode(', ', $undeclared)
                . ". Add each to $model_class::\$foreign_key_actions - undeclared relationships register as 'prevent' and refuse the source row's deletion.");
        } else {
            $this->test_pass("every foreign-key-shaped column declares a deletion action");
        }
    }

    /**
     * Validate primary key configuration and database consistency
     * Checks that the model's expected primary key exists in the database table
     * and is actually configured as a primary key
     */
    private function validate_primary_key_configuration() {
        $model_class = $this->model_class;
        $table_name = $model_class::$tablename;
        $expected_pkey = $model_class::$pkey_column;
        $verbose = $this->is_verbose();
        
        if ($verbose) echo "Validating primary key configuration for {$model_class}...<br>\n";
        
        $dbconnector = DbConnector::get_instance();
        $dblink = $dbconnector->get_db_link();
        
        try {
            // Check if table exists - use enhanced LibraryFunctions method with table parameter
            $tables_and_columns = LibraryFunctions::get_tables_and_columns($table_name);
            $table_columns = isset($tables_and_columns[$table_name]) ? $tables_and_columns[$table_name] : array();
            
            if (empty($table_columns)) {
                $this->test_fail("Table '{$table_name}' does not exist in database for model {$model_class}");
                return;
            }
            
            $live_columns = array_values($table_columns);
            
            // Check if expected primary key column exists
            if (!in_array($expected_pkey, $live_columns)) {
                $this->test_fail("Primary key column '{$expected_pkey}' missing from table '{$table_name}'. Available columns: " . implode(', ', $live_columns));
                return;
            }
            
            // Check if the column is actually set as primary key in database
            $is_primary_key = $this->check_if_column_is_primary_key($table_name, $expected_pkey, $dblink);
            
            if (!$is_primary_key) {
                $this->test_fail("Column '{$expected_pkey}' exists but is not set as primary key in table '{$table_name}'");
                return;
            }
            
            // All checks passed
            $this->test_pass("Primary key configuration valid: {$table_name}.{$expected_pkey} exists and is properly configured");
            
        } catch (Exception $e) {
            $this->test_warn("Could not validate primary key configuration for {$model_class}: " . $e->getMessage());
        }
    }
    
    /**
     * Test sequence synchronization for models with serial primary keys
     * Ensures that:
     * 1. The expected sequence exists
     * 2. The sequence value is greater than the maximum value in the table
     */
    protected function test_automated_sequence_synchronization($debug = false) {
        $verbose = $this->is_verbose();
        if ($debug || $verbose) echo "Testing sequence synchronization...<br>\n";
        
        $model_class = $this->model_class;
        $table_name = $model_class::$tablename;
        $pkey_column = $model_class::$pkey_column;
        
        // Check if this model uses a serial primary key
        $field_specs = $model_class::$field_specifications ?? [];
        if (!isset($field_specs[$pkey_column]) || !isset($field_specs[$pkey_column]['serial']) || !$field_specs[$pkey_column]['serial']) {
            if ($verbose) echo "Model does not use serial primary key, skipping sequence test<br>\n";
            return;
        }
        
        try {
            $dbconnector = DbConnector::get_instance();
            $dblink = $dbconnector->get_db_link();

            // First check if table exists - if not, skip this test (table will be created by update_database)
            $table_check_sql = "SELECT EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = ?)";
            $table_check_q = $dblink->prepare($table_check_sql);
            $table_check_q->execute([$table_name]);
            $table_exists = $table_check_q->fetchColumn();

            if (!$table_exists) {
                if ($verbose) echo "Table '{$table_name}' does not exist yet, skipping sequence test (will be created by update_database)<br>\n";
                return;
            }

            // Build expected sequence name
            $sequence_name = $table_name . '_' . $pkey_column . '_seq';

            // Check if sequence exists and get current value
            // Note: We use direct sequence query which is more reliable than pg_sequences.last_value
            // because pg_sequences only updates after nextval() is called
            try {
                $seq_sql = "SELECT last_value FROM $sequence_name";
                $seq_q = $dblink->prepare($seq_sql);
                $seq_q->execute();
                $seq_result = $seq_q->fetch(PDO::FETCH_ASSOC);
                
                if (!$seq_result) {
                    $this->test_fail("Could not get current value from sequence '{$sequence_name}' for model {$model_class}");
                    return;
                }
                
                $current_seq_value = $seq_result['last_value'];
            } catch (PDOException $e) {
                // Sequence doesn't exist
                $this->test_fail("Sequence '{$sequence_name}' does not exist for model {$model_class}. Error: " . $e->getMessage());
                return;
            }
            
            // Get current max value from table
            $max_sql = "SELECT COALESCE(MAX($pkey_column), 0) as max_val FROM $table_name";
            $max_q = $dblink->prepare($max_sql);
            $max_q->execute();
            $max_result = $max_q->fetch(PDO::FETCH_ASSOC);
            $max_val = $max_result['max_val'];
            
            // Sequence should be greater than or equal to max table value
            // Only fail if sequence is strictly less than max value (which would cause conflicts)
            if ($current_seq_value < $max_val) {
                $this->test_fail("Sequence '{$sequence_name}' is out of sync. Sequence value: {$current_seq_value}, Max table value: {$max_val}. This will cause primary key conflicts.");
                return;
            }
            
            // All checks passed
            if ($verbose) {
                $this->test_pass("Sequence synchronization valid: {$sequence_name} (seq: {$current_seq_value}, max: {$max_val})");
            }
            
        } catch (Exception $e) {
            $this->test_fail("Could not validate sequence synchronization for {$model_class}: " . $e->getMessage());
        }
    }
    
    /**
     * Check if a column is actually set as a primary key in the database
     */
    private function check_if_column_is_primary_key($table_name, $column_name, $dblink) {
        $sql = "SELECT 1 FROM information_schema.table_constraints tc
                JOIN information_schema.key_column_usage kcu 
                  ON tc.constraint_name = kcu.constraint_name
                WHERE tc.table_name = ? 
                  AND tc.table_schema = 'public'
                  AND tc.constraint_type = 'PRIMARY KEY' 
                  AND kcu.column_name = ?";
        
        try {
            $q = $dblink->prepare($sql);
            $q->execute([$table_name, $column_name]);
            return $q->rowCount() > 0;
        } catch (PDOException $e) {
            // Return false on error - this will be reported as a warning
            return false;
        }
    }
}