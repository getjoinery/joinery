#!/usr/bin/env bash
#version 3.19 - A rollback puts back the whole previous version. The old maintenance_scripts are kept in
#   public_html_last/.release_last (where upgrade.php keeps them) before the deploy replaces them, and
#   both rollbacks put them back with the web tree; the rollback by hand copies hidden files too. A
#   rollback after update_database started says the database stays as the failed version left it.
#   The exit trap rolls back only a backup this run made, and reports a failed permissions fix
#version 3.18 - A failure after the deploy is rolled back in one place, the exit trap. The three inline PHP
#   blocks are gone: each handed performRollback() a path where it takes a site name, so it always reported a
#   failed rollback before the trap did the real one, and each loaded the site from a root php -r
#   (specs/root_loads_no_plugin_class.md WP9)
#version 3.17 - update_database runs as www-data when the script is root: it loads plugin code
#version 3.16 - After the database copy, site_db_role.sh gives the target site its own database role and
#               hands the copy to it (mail_access_hardening WP4)
#version 3.15 - The permissions-fix banner and the cache-move hints describe what fix_permissions.sh
#               sets; they named group user1 and 770, which no install has used since the read-only tree
#version 3.14 - Validators no longer narrate; dropped the ignored verbose argument
# MODIFIED v3.12: Changed from "add new themes" to "update installed themes only" model
# MODIFIED v3.12: Now uses sparse checkout to only fetch themes already in public_html
# MODIFIED v3.12: Replaced preserveCustomThemesPlugins with updateInstalledThemesOnly
# MODIFIED v3.12: New sites get themes from tar archive during install.sh site
# MODIFIED v3.11: Centralized permissions to fix_permissions.sh
# MODIFIED v3.8: Renamed "maintenance scripts" to "maintenance_scripts" (underscore instead of space)
# MODIFIED v3.8: Updated git sparse-checkout to use "maintenance_scripts"
# MODIFIED v3.8: Updated all path references to use underscore notation
# MODIFIED v3.7: Theme and plugins now in public_html/ in repository (not root)
# MODIFIED v3.7: Removed separate theme/plugin sparse checkout (now part of public_html checkout)
# MODIFIED v3.7: Renamed deploy_theme_plugin() to deploy_maintenance_scripts()
# MODIFIED v3.7: Simplified deployment - repository structure matches deployment structure
# MODIFIED: Added comprehensive PHP syntax validation during deployment
# MODIFIED: Added plugin loading test with proper PathHelper context
# MODIFIED: Added basic runtime bootstrap test
# MODIFIED: Added manual rollback capability with optional directory selection
# MODIFIED: Preserve staging directory on deployment failures for debugging
# MODIFIED: Added --norollback flag to disable rollback functionality
# MODIFIED: Improved rollback functionality to handle directory conflicts
# MODIFIED: Added trap-based automatic rollback system
# MODIFIED v3.51: Fixed atomic backup using cp instead of mv with glob to preserve all files including hidden
# MODIFIED v3.51: Removed dangerous || true that masked backup failures
# MODIFIED v3.51: Replaced PHP/PathHelper-dependent rollback with pure bash implementation for reliability
# MODIFIED v3.51: Added backup verification step before proceeding with deployment
# MODIFIED v3.51: Automatic cache directory migration from public_html to site root with failure handling
# MODIFIED v3.51: Removed blocking .htaccess creation in backup/failed directories (caused rollback access issues)

# Deploy script version
DEPLOY_VERSION="3.16"  # 3.16: no plugin loading step; it matched no plugin file, so it checked nothing

# Capture script directory at startup (before any cd commands change working directory)
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# Helper function for verbose output
verbose_echo() {
    if [ "$VERBOSE" = true ]; then
        echo "$@"
    fi
}

# Calculate deployment hash for comparing sites
calculate_deployment_hash() {
    local site_path="$1"
    find "$site_path" -type f \( -name "*.php" -o -name "*.js" -o -name "*.css" \) -print0 2>/dev/null | sort -z | xargs -0 cat 2>/dev/null | md5sum | cut -d' ' -f1
}

# Simple JSON value extractor (no jq dependency)
get_json_value() {
    local json_file="$1"
    local key="$2"
    local default_value="$3"
    
    if [[ ! -f "$json_file" ]]; then
        echo "$default_value"
        return
    fi
    
    # Extract value using sed and grep (handles quoted strings)
    local value=$(grep -o "\"$key\"[[:space:]]*:[[:space:]]*\"[^\"]*\"" "$json_file" 2>/dev/null | sed "s/.*\"$key\"[[:space:]]*:[[:space:]]*\"\([^\"]*\)\".*/\1/")
    
    # Handle boolean values
    if [[ -z "$value" ]]; then
        value=$(grep -o "\"$key\"[[:space:]]*:[[:space:]]*[a-z]*" "$json_file" 2>/dev/null | sed "s/.*\"$key\"[[:space:]]*:[[:space:]]*\([a-z]*\).*/\1/")
    fi
    
    if [[ -n "$value" ]]; then
        echo "$value"
    else
        echo "$default_value"
    fi
}

# Global deployment state
DEPLOYMENT_SUCCESS=false
DEPLOYMENT_STARTED=false
DISABLE_ROLLBACK=false
TARGET_SITE=""

# Where the previous maintenance_scripts are kept inside public_html_last: the
# directory DeploymentHelper::keepPreviousRelease() uses. A rollback by hand of
# a backup upgrade.php made also puts back the manifest pair it kept there.
PREVIOUS_RELEASE_DIR=".release_last"
# Set once this run has backed up the code and kept the maintenance_scripts.
# The exit trap rolls back only then: a public_html_last an earlier run left
# is not this run's to put back.
BACKUP_MADE=false
# Set once update_database has been started: no rollback undoes what it did.
DATABASE_UPDATE_STARTED=false

# Keep the site's maintenance_scripts inside its code backup, before the deploy
# replaces them. A site with none has nothing to keep.
keep_previous_maintenance_scripts() {
    local site_root="$1" backup_dir="$2"
    local keep_dir="$backup_dir/$PREVIOUS_RELEASE_DIR"
    rm -rf "${keep_dir:?}"
    [[ -d "$site_root/maintenance_scripts" ]] || return 0
    mkdir -p "$keep_dir" && cp -a "$site_root/maintenance_scripts" "$keep_dir/maintenance_scripts"
}

# Put the kept maintenance_scripts back in place of the ones a failed deploy
# left, and the manifest pair where the backup holds one. The kept copy is made
# whole beside the live one, then the two are swapped by rename, so the site
# never holds part of a tree; a failed swap puts the live one back. Nothing
# kept is a no-op.
restore_previous_maintenance_scripts() {
    local site_root="$1" backup_dir="$2"
    local keep_dir="$backup_dir/$PREVIOUS_RELEASE_DIR"
    local kept="$keep_dir/maintenance_scripts"
    local live="$site_root/maintenance_scripts"
    local incoming="$site_root/maintenance_scripts_restoring"
    local replaced="$site_root/maintenance_scripts_replaced"
    local ok=true rel
    if [[ -d "$kept" ]]; then
        rm -rf "${incoming:?}" "${replaced:?}"
        if [[ -e "$incoming" || -e "$replaced" ]]; then
            ok=false   # a leftover that will not go: copying into it would nest the tree
        elif ! cp -a "$kept" "$incoming"; then
            ok=false
        elif [[ -e "$live" ]] && ! mv "$live" "$replaced"; then
            ok=false
        elif ! mv "$incoming" "$live"; then
            [[ -e "$replaced" ]] && mv "$replaced" "$live"
            ok=false
        fi
        if [ "$ok" = true ]; then
            rm -rf "${replaced:?}" || echo "  Note: the replaced scripts are left at $replaced."
            echo "  Previous maintenance_scripts put back."
        else
            rm -rf "${incoming:?}"
            echo "  WARNING: could not put back the previous maintenance_scripts (kept at $kept)."
        fi
    fi
    for rel in RELEASE_MANIFEST RELEASE_MANIFEST.sig; do
        [[ -f "$keep_dir/$rel" ]] || continue
        if cp -a "$keep_dir/$rel" "$site_root/$rel"; then
            echo "  Previous $rel put back."
        else
            echo "  WARNING: could not put back the previous $rel (kept at $keep_dir/$rel)."
            ok=false
        fi
    done
    [ "$ok" = true ]
}

# Cleanup function that runs on script exit
cleanup_and_rollback() {
    local exit_code=$?
    
    # Don't rollback if deployment succeeded or if rollback is disabled
    if [ "$DEPLOYMENT_SUCCESS" = true ] || [ "$DISABLE_ROLLBACK" = true ]; then
        if [ "$DEPLOYMENT_SUCCESS" = true ]; then
            echo "========================================="
            echo "SUCCESS: Full deployment to live site '$TARGET_SITE' complete!"
            echo "Permissions have been fixed automatically."
            echo "========================================="
        fi
        exit $exit_code
    fi
    
    # Don't rollback if deployment never started (early validation failures)
    if [ "$DEPLOYMENT_STARTED" = false ]; then
        echo "Deployment failed before starting. No rollback needed."
        exit $exit_code
    fi
    
    # Don't rollback before this run made its own backup: nothing was replaced,
    # and a backup an earlier run left is not this run's
    if [ "$BACKUP_MADE" = false ]; then
        echo "Nothing of this run's to roll back: it failed before it backed up the current"
        echo "version, or there was none (first deployment). What it deployed, if anything, is"
        echo "left in place at /var/www/html/$TARGET_SITE/public_html"
        exit $exit_code
    fi

    # Only rollback if we have a target site and deployment started
    if [ -n "$TARGET_SITE" ] && [ "$DEPLOYMENT_STARTED" = true ]; then
        echo ""
        echo "========================================="
        echo "DEPLOYMENT FAILED - AUTOMATIC ROLLBACK"
        echo "========================================="
        echo "Attempting automatic rollback for site: $TARGET_SITE"

        # Pure bash rollback - no PHP dependencies
        local site_root="/var/www/html/$TARGET_SITE"
        local public_html_dir="$site_root/public_html"
        local backup_dir="$site_root/public_html_last"
        local failed_dir="$site_root/public_html_failed_$(date +%Y%m%d_%H%M%S)"

        # Check if backup exists
        if [[ ! -d "$backup_dir" ]] || [[ -z "$(ls -A "$backup_dir" 2>/dev/null)" ]]; then
            echo "✗ Automatic rollback failed: No backup found at $backup_dir"
            echo "  This may be an initial deployment with no previous version."
            echo "  Manual intervention required."
            echo "  Current deployment preserved at: $public_html_dir"
        else
            # Preserve failed deployment for debugging
            echo "Preserving failed deployment at: $failed_dir"
            if [[ -d "$public_html_dir" ]] && [[ -n "$(ls -A "$public_html_dir" 2>/dev/null)" ]]; then
                if mv "$public_html_dir" "$failed_dir" 2>/dev/null; then
                    verbose_echo "Failed deployment moved to $failed_dir"
                else
                    echo "Warning: Could not move failed deployment (will remove instead)"
                    rm -rf "${public_html_dir:?}"
                fi
            fi

            # Recreate public_html directory
            mkdir -p "$public_html_dir"

            # Restore from backup
            echo "Restoring from backup: $backup_dir"
            if cp -a "$backup_dir/." "$public_html_dir/"; then
                # The kept maintenance_scripts are the backup's, never the web
                # tree's: they go back to the site root.
                rm -rf "${public_html_dir:?}/$PREVIOUS_RELEASE_DIR"
                local scripts_back=true permissions_fixed=true
                restore_previous_maintenance_scripts "$site_root" "$backup_dir" || scripts_back=false

                # Fix permissions after rollback using centralized script
                fix_permissions "$TARGET_SITE" --production || permissions_fixed=false

                if [ "$scripts_back" = true ] && [ "$permissions_fixed" = true ]; then
                    echo "✓ Automatic rollback completed successfully."
                    echo "  Site restored to previous working version."
                else
                    echo "✗ Automatic rollback incomplete: the code is back."
                    [ "$scripts_back" = true ] || echo "  The previous maintenance_scripts are not."
                    [ "$permissions_fixed" = true ] || echo "  The permissions fix failed."
                    echo "  Manual intervention required."
                fi
                if [[ -d "$failed_dir" ]]; then
                    echo "  Failed deployment preserved at: $failed_dir"
                fi
                if [ "$DATABASE_UPDATE_STARTED" = true ]; then
                    echo "  NOTE: update_database had started. The database stays as the failed version"
                    echo "  left it: tables, columns and migrations it added are still there under the"
                    echo "  restored code. Run the build again once the failure is fixed."
                fi
            else
                echo "✗ Automatic rollback failed: Could not restore from backup"
                echo "  Manual intervention required."
                if [[ -d "$failed_dir" ]]; then
                    echo "  Failed deployment at: $failed_dir"
                fi
            fi
        fi
    fi
    
    exit $exit_code
}

# Set up trap to run cleanup on script exit
trap cleanup_and_rollback EXIT

REPO_URL="git@github.com:getjoinery/joinery.git"

# Theme/Plugin repository is same as main repo now (single repository)
THEME_PLUGIN_REPO_URL="$REPO_URL"

# Function to fix permissions - calls centralized fix_permissions.sh script
fix_permissions() {
    local target_site="$1"
    local mode="${2:---production}"  # Default to production mode

    # Use global SCRIPT_DIR captured at startup (working directory may have changed)
    local fix_script="$SCRIPT_DIR/fix_permissions.sh"

    if [ "$VERBOSE" = true ]; then
        echo "Fixing permissions for $target_site (mode: $mode)..."
    fi

    # Check if fix_permissions.sh exists
    if [[ ! -f "$fix_script" ]]; then
        echo "ERROR: fix_permissions.sh not found at $fix_script"
        return 1
    fi

    # Call the centralized script
    if [ "$EUID" -eq 0 ]; then
        # Running as root, call directly
        "$fix_script" "$target_site" "$mode"
    else
        # Not root, warn and attempt anyway
        if [ "$VERBOSE" = true ]; then
            echo "WARNING: Not running as root/sudo. Permission changes may fail."
            echo "For best results, run this script with: sudo $0 $*"
        fi
        "$fix_script" "$target_site" "$mode" 2>/dev/null || {
            echo "  Permissions update failed (try running with sudo)"
            return 1
        }
    fi
}

# Function to handle test failures with --norollback support
handle_test_failure() {
    local error_message="$1"
    local staging_dir="$2"

    echo "ERROR: $error_message"
    echo "DEBUGGING: Staging directory preserved at: $staging_dir"

    if [ "$DISABLE_ROLLBACK" = true ]; then
        echo ""
        echo "--norollback flag detected: Proceeding with deployment despite test failures."
        echo "WARNING: Tests failed but deployment will continue. Manual intervention may be required."
        echo ""
        return 0  # Continue with deployment
    else
        exit 1    # Exit normally if rollback is enabled
    fi
}

# Function to get list of installed themes/plugins for sparse checkout
get_installed_extensions() {
    local extension_type="$1"  # "theme" or "plugins"
    local public_html_dir="$2"
    local extensions=""

    if [[ -d "$public_html_dir/$extension_type" ]]; then
        for ext_dir in "$public_html_dir/$extension_type"/*; do
            if [[ -d "$ext_dir" ]]; then
                local ext_name=$(basename "$ext_dir")
                if [[ -n "$extensions" ]]; then
                    extensions="$extensions $ext_name"
                else
                    extensions="$ext_name"
                fi
            fi
        done
    fi
    echo "$extensions"
}

# Function to update only installed themes and plugins (update-only model)
# This is the new v3.12 approach: no new themes are added, only existing ones updated
update_installed_themes_plugins() {
    local target_site="$1"
    local staging_dir="/var/www/html/$target_site/public_html_stage"
    local public_html_dir="/var/www/html/$target_site/public_html"

    echo "Updating installed themes and plugins (update-only model)..."

    # Validate that staging directory exists
    if [[ ! -d "$staging_dir" ]]; then
        echo "ERROR: Staging directory not found: $staging_dir"
        return 1
    fi

    local themes_updated=0
    local themes_preserved=0
    local plugins_updated=0
    local plugins_preserved=0

    # Process ONLY themes already in public_html
    if [[ -d "$public_html_dir/theme" ]]; then
        for theme_dir in "$public_html_dir/theme"/*; do
            if [[ -d "$theme_dir" ]]; then
                local theme_name=$(basename "$theme_dir")
                local staged_theme="$staging_dir/theme/$theme_name"
                local manifest_file="$theme_dir/theme.json"

                # Check if theme exists in staging (repository)
                if [[ -d "$staged_theme" ]]; then
                    # Read installed theme's manifest to determine receives_upgrades flag
                    local receives_upgrades="true"
                    if [[ -f "$manifest_file" ]]; then
                        receives_upgrades=$(get_json_value "$manifest_file" "receives_upgrades" "true")
                    fi

                    if [[ "$receives_upgrades" == "true" ]]; then
                        verbose_echo "  Updating theme: $theme_name"
                        rm -rf "${theme_dir:?}"
                        cp -r "$staged_theme" "$public_html_dir/theme/"
                        ((themes_updated++))
                    else
                        verbose_echo "  Preserved theme (receives_upgrades=false): $theme_name"
                        ((themes_preserved++))
                    fi
                else
                    # Theme not in repo (uploaded directly) - preserve it
                    verbose_echo "  Preserved uploaded theme: $theme_name (not in repo)"
                    ((themes_preserved++))
                fi
            fi
        done
    fi

    # Process ONLY plugins already in public_html
    if [[ -d "$public_html_dir/plugins" ]]; then
        for plugin_dir in "$public_html_dir/plugins"/*; do
            if [[ -d "$plugin_dir" ]]; then
                local plugin_name=$(basename "$plugin_dir")
                local staged_plugin="$staging_dir/plugins/$plugin_name"
                local manifest_file="$plugin_dir/plugin.json"

                # Check if plugin exists in staging (repository)
                if [[ -d "$staged_plugin" ]]; then
                    # Read installed plugin's manifest to determine receives_upgrades flag
                    local receives_upgrades="true"
                    if [[ -f "$manifest_file" ]]; then
                        receives_upgrades=$(get_json_value "$manifest_file" "receives_upgrades" "true")
                    fi

                    if [[ "$receives_upgrades" == "true" ]]; then
                        verbose_echo "  Updating plugin: $plugin_name"
                        rm -rf "${plugin_dir:?}"
                        cp -r "$staged_plugin" "$public_html_dir/plugins/"
                        ((plugins_updated++))
                    else
                        verbose_echo "  Preserved plugin (receives_upgrades=false): $plugin_name"
                        ((plugins_preserved++))
                    fi
                else
                    # Plugin not in repo (uploaded directly) - preserve it
                    verbose_echo "  Preserved uploaded plugin: $plugin_name (not in repo)"
                    ((plugins_preserved++))
                fi
            fi
        done
    fi

    echo "✓ Themes: $themes_updated updated, $themes_preserved preserved"
    echo "✓ Plugins: $plugins_updated updated, $plugins_preserved preserved"
    return 0
}

# Function to deploy maintenance scripts from repository
# NOTE: Themes and plugins are now in public_html/ in repository and come automatically with main checkout
deploy_maintenance_scripts() {
    local target_site="$1"
    local site_root="/var/www/html/$target_site"

    echo "Downloading maintenance scripts from joinery repository to $target_site..."

    # DEPLOY MAINTENANCE_SCRIPTS to /var/www/html/sitename/maintenance_scripts
    verbose_echo "Setting up maintenance_scripts deployment to $site_root/maintenance_scripts..."
    local maintenance_stage_dir="$site_root/maintenance_scripts_stage"
    rm -rf "${maintenance_stage_dir:?}"
    mkdir -p "$maintenance_stage_dir"

    # Clone repo for maintenance_scripts
    verbose_echo "Cloning maintenance_scripts from: $THEME_PLUGIN_REPO_URL"
    if [ "$VERBOSE" = true ]; then
        git clone --no-checkout "$THEME_PLUGIN_REPO_URL" "$maintenance_stage_dir"
    else
        git clone --quiet --no-checkout "$THEME_PLUGIN_REPO_URL" "$maintenance_stage_dir" 2>/dev/null
    fi
    cd "$maintenance_stage_dir" || exit 1
    git config core.sparseCheckout true
    git sparse-checkout init --cone
    git sparse-checkout set "maintenance_scripts"
    if [ "$VERBOSE" = true ]; then
        git checkout main
    else
        git checkout --quiet main 2>/dev/null
    fi
    rm -rf .git
    cd - > /dev/null

    # Deploy maintenance_scripts directly to site root
    if [[ -d "$maintenance_stage_dir/maintenance_scripts" ]]; then
        verbose_echo "Deploying maintenance scripts..."

        # Remove old maintenance_scripts if exists (the run kept a copy of them
        # in public_html_last when it backed up the code)
        rm -rf "${site_root:?}/maintenance_scripts"

        # Move to site root
        mv "$maintenance_stage_dir/maintenance_scripts" "$site_root/maintenance_scripts" || {
            echo "ERROR: Failed to deploy maintenance scripts"
            return 1
        }

        # Make scripts executable
        chmod +x "$site_root/maintenance_scripts"/*.sh 2>/dev/null || true

        verbose_echo "Maintenance scripts deployed successfully"
    else
        echo "WARNING: No maintenance scripts directory found in joinery repository"
        # Not a fatal error - deployment can continue without maintenance scripts
    fi

    # Cleanup staging directory
    verbose_echo "Cleaning up maintenance staging directory..."
    rm -rf "${maintenance_stage_dir:?}"

    echo "Maintenance scripts download from joinery repository complete."
    return 0
}

# Function to show usage
show_usage() {
    echo "Usage:"
    echo "  $0 [site_name]                    # Full deploy to live site"
    echo "  $0 [site_name] --test             # Full deploy to test site (site_name_test)"
    echo "  $0 [site_name] --fast             # Fast deploy (skips plugin/bootstrap/model tests)"
    echo "  $0 [site_name] --fix-permissions  # Fix permissions only (no deployment)"
    echo "  $0 [site_name] --rollback [dir]   # Manual rollback to last backup or specified directory"
    echo "  $0 [site_name] --norollback       # Disable rollback on deployment failure"
    echo "  $0 [site_name] --verbose          # Show detailed output (git clones, individual files, etc.)"
    echo ""
    echo "Examples:"
    echo "  $0 getjoinery                     # Full deploy to getjoinery (live)"
    echo "  $0 getjoinery --test              # Full deploy to getjoinery_test"
    echo "  $0 getjoinery --fast              # Fast deploy (PHP syntax check only)"
    echo "  $0 getjoinery --fix-permissions   # Fix permissions on getjoinery"
    echo "  $0 getjoinery --rollback          # Rollback to public_html_last"
    echo "  $0 getjoinery --rollback public_html_failed_20240907_143000  # Rollback to specific failed deployment"
    echo "  $0 getjoinery --test --norollback # Full deploy to test site without rollback"
    echo ""
    echo "Note: Permission fixes work best when run with sudo"
    echo "      --fast skips plugin loading, bootstrap, and model tests (keeps PHP syntax validation)"
    echo "Test site will be available at: https://test.[domain].com"
}


# Parse arguments
if [ "$1" == "" ] || [ "$1" == "--help" ] || [ "$1" == "-h" ]; then
    show_usage
    exit 1
fi

LIVE_SITE="$1"
IS_TEST_DEPLOY=false
IS_FIX_PERMISSIONS_ONLY=false
IS_MANUAL_ROLLBACK=false
DISABLE_ROLLBACK=false
ROLLBACK_SOURCE_DIR=""
VERBOSE=false
FAST_MODE=false

# Parse arguments with better handling for rollback directory parameter
i=1
while [ $i -le $# ]; do
    arg="${!i}"
    case $arg in
        --test)
            IS_TEST_DEPLOY=true
            ;;
        --fix-permissions)
            IS_FIX_PERMISSIONS_ONLY=true
            ;;
        --rollback)
            IS_MANUAL_ROLLBACK=true
            # Check if next argument is a directory name (not another flag)
            next_i=$((i + 1))
            if [ $next_i -le $# ]; then
                next_arg="${!next_i}"
                if [[ ! "$next_arg" =~ ^-- ]]; then
                    ROLLBACK_SOURCE_DIR="$next_arg"
                    i=$next_i  # Skip the next argument since we consumed it
                fi
            fi
            ;;
        --norollback)
            DISABLE_ROLLBACK=true
            ;;
        --verbose|-v)
            VERBOSE=true
            ;;
        --fast)
            FAST_MODE=true
            ;;
    esac
    i=$((i + 1))
done

# Set target site and deploy type
if [ "$IS_TEST_DEPLOY" = true ]; then
    TARGET_SITE="${LIVE_SITE}_test"
    if [ "$IS_FIX_PERMISSIONS_ONLY" = true ]; then
        DEPLOY_TYPE="PERMISSIONS-ONLY (TEST)"
    else
        DEPLOY_TYPE="FULL (TEST)"
    fi
else
    TARGET_SITE="$LIVE_SITE"
    if [ "$IS_FIX_PERMISSIONS_ONLY" = true ]; then
        DEPLOY_TYPE="PERMISSIONS-ONLY (LIVE)"
    else
        DEPLOY_TYPE="FULL (LIVE)"
    fi
fi

# Add rollback status to deploy type if disabled
if [ "$DISABLE_ROLLBACK" = true ]; then
    DEPLOY_TYPE="$DEPLOY_TYPE - ROLLBACK DISABLED"
fi

# Add fast mode status to deploy type
if [ "$FAST_MODE" = true ]; then
    DEPLOY_TYPE="$DEPLOY_TYPE - FAST MODE"
fi

# SAFETY CHECK: Ensure live site exists (needed for both live and test deploys)
if [[ ! -d "/var/www/html/$LIVE_SITE" ]]; then
    echo "ERROR: Live site directory '/var/www/html/$LIVE_SITE' does not exist."
    echo "Please verify the site name is correct."
    exit 1
fi

# SAFETY CHECK: Prevent accidental test deploy to live site name
if [ "$IS_TEST_DEPLOY" = true ] && [ "$LIVE_SITE" = "$TARGET_SITE" ]; then
    echo "ERROR: Safety check failed. Cannot deploy test to same name as live site."
    exit 1
fi

# SAFETY CHECK: Ensure target site exists for permissions-only operations  
if [ "$IS_FIX_PERMISSIONS_ONLY" = true ] && [[ ! -d "/var/www/html/$TARGET_SITE" ]]; then
    echo "ERROR: Target site directory '/var/www/html/$TARGET_SITE' does not exist."
    echo "Please verify the site name is correct."
    exit 1
fi

# IF PERMISSIONS-ONLY, HANDLE AND EXIT
if [ "$IS_FIX_PERMISSIONS_ONLY" = true ]; then
    echo "========================================="
    echo "PERMISSIONS FIX:"
    echo "Target site: $TARGET_SITE"
    echo "========================================="
    echo "This will fix permissions for: /var/www/html/$TARGET_SITE"
    echo "Code: the tree owner, 755/644. Data (uploads, cache, logs): www-data:www-data 770 (fix_permissions.sh)"
    echo "========================================="
    read -p "Continue with permission fix? (y/N): " -n 1 -r
    echo
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        echo "Permission fix cancelled."
        exit 0
    fi
    
    fix_permissions "$TARGET_SITE"
    
    echo "========================================="
    echo "SUCCESS: Permissions fixed for '$TARGET_SITE'!"
    echo "========================================="
    exit 0
fi

# IF MANUAL ROLLBACK, HANDLE AND EXIT
if [ "$IS_MANUAL_ROLLBACK" = true ]; then
    echo "========================================="
    echo "MANUAL ROLLBACK:"
    echo "Target site: $TARGET_SITE"
    echo "========================================="
    
    # Determine source directory for rollback
    site_root="/var/www/html/$TARGET_SITE"
    public_html_dir="$site_root/public_html"
    source_dir=""
    
    if [ -n "$ROLLBACK_SOURCE_DIR" ]; then
        # User specified a directory
        if [[ "$ROLLBACK_SOURCE_DIR" =~ ^/ ]]; then
            # Absolute path provided
            source_dir="$ROLLBACK_SOURCE_DIR"
        else
            # Relative path - assume it's under the site root
            source_dir="$site_root/$ROLLBACK_SOURCE_DIR"
        fi
        
        if [[ ! -d "$source_dir" ]]; then
            echo "ERROR: Specified rollback directory does not exist: $source_dir"
            exit 1
        fi
        
        if [[ -z "$(ls -A "$source_dir" 2>/dev/null)" ]]; then
            echo "ERROR: Specified rollback directory is empty: $source_dir"
            exit 1
        fi
        
        echo "Rollback source: $source_dir"
    else
        # Default to public_html_last
        source_dir="$site_root/public_html_last"
        
        if [[ ! -d "$source_dir" ]] || [[ -z "$(ls -A "$source_dir" 2>/dev/null)" ]]; then
            echo "ERROR: Default backup directory not found or empty: $source_dir"
            echo ""
            echo "Available rollback options:"
            for dir in "$site_root"/public_html_failed_* "$site_root/public_html_last"; do
                if [[ -d "$dir" ]] && [[ -n "$(ls -A "$dir" 2>/dev/null)" ]]; then
                    echo "  $(basename "$dir")"
                fi
            done
            echo ""
            echo "Usage: $0 $LIVE_SITE --rollback [directory_name]"
            exit 1
        fi
        
        echo "Rollback source: $source_dir (default backup)"
    fi
    
    echo "Current deployment: $public_html_dir"
    echo "Failed deployment will be preserved for debugging"
    echo "========================================="
    read -p "Continue with rollback? (y/N): " -n 1 -r
    echo
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        echo "Rollback cancelled."
        exit 0
    fi
    
    # Perform the rollback using modified logic
    echo "Starting rollback process..."
    
    # Create a temporary directory for the current deployment
    failed_dir="$site_root/public_html_failed_$(date +%Y%m%d_%H%M%S)"
    echo "Moving current deployment to: $failed_dir"
    
    # Move the current public_html to preserve it for debugging
    if [[ -d "$public_html_dir" ]]; then
        mv "$public_html_dir" "$failed_dir" || {
            echo "ERROR: Could not move current deployment"
            exit 1
        }
    fi
    
    # Recreate public_html directory
    mkdir -p "$public_html_dir"
    
    # Restore from source directory
    echo "Restoring from: $source_dir"
    cp -a "$source_dir/." "$public_html_dir/" || {
        echo "ERROR: Failed to restore from source directory"
        exit 1
    }
    # The maintenance_scripts kept with that copy go back to the site root
    rm -rf "${public_html_dir:?}/$PREVIOUS_RELEASE_DIR"
    scripts_back=true
    restore_previous_maintenance_scripts "$site_root" "$source_dir" || scripts_back=false
    
    # Fix permissions using centralized script
    permissions_fixed=true
    fix_permissions "$TARGET_SITE" --production || permissions_fixed=false

    if [ "$scripts_back" = false ] || [ "$permissions_fixed" = false ]; then
        echo "ERROR: Rollback incomplete: the code is back from $source_dir."
        [ "$scripts_back" = true ] || echo "  The previous maintenance_scripts are not."
        [ "$permissions_fixed" = true ] || echo "  The permissions fix failed."
        exit 1
    fi

    echo "========================================="
    echo "SUCCESS: Manual rollback completed for '$TARGET_SITE'!"
    echo "Restored from: $source_dir"
    echo "Previous deployment preserved at: $failed_dir"
    echo "========================================="
    exit 0
fi

deploy_directory="/var/www/html/$TARGET_SITE"

# Show deployment configuration
echo "========================================="
echo "DEPLOY.SH VERSION: $DEPLOY_VERSION"
echo "DEPLOYMENT CONFIGURATION:"
echo "Deploy type: $DEPLOY_TYPE"
echo "Live site: $LIVE_SITE"
echo "Target site: $TARGET_SITE"
echo "Target directory: $deploy_directory"
if [ "$DISABLE_ROLLBACK" = true ]; then
    echo "Rollback: DISABLED"
else
    echo "Rollback: ENABLED"
fi
echo "========================================="

if [ "$IS_TEST_DEPLOY" = true ]; then
    echo "This will:"
    echo "1. Copy database: $LIVE_SITE -> $TARGET_SITE"
    echo "2. Deploy code to: $deploy_directory"
    echo "3. Deploy fresh theme/plugins from repository"
    echo "========================================="
    read -p "Continue with FULL deployment to TEST site? (y/N): " -n 1 -r
    echo
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        echo "Deployment cancelled."
        exit 0
    fi
else
    echo "This will deploy to the LIVE site: $TARGET_SITE"
    echo "This includes fresh theme/plugins from repository"
    echo "========================================="
    read -p "Continue with FULL LIVE deployment? (y/N): " -n 1 -r
    echo
    if [[ ! $REPLY =~ ^[Yy]$ ]]; then
        echo "Deployment cancelled."
        exit 0
    fi
fi

# CREATE DEPLOY DIRECTORY AND STRUCTURE IF IT DOESN'T EXIST (for test deploys)
if [ "$IS_TEST_DEPLOY" = true ] && [[ ! -d $deploy_directory ]]; then
    echo "Deploy directory $deploy_directory does not exist. Creating it..."
    mkdir -p "$deploy_directory"
    mkdir -p "$deploy_directory/public_html"
    mkdir -p "$deploy_directory/logs"
    mkdir -p "$deploy_directory/theme"
    mkdir -p "$deploy_directory/plugins"
    mkdir -p "$deploy_directory/static_files"
    mkdir -p "$deploy_directory/uploads"
    mkdir -p "$deploy_directory/storage"
    echo "Created directory structure for $TARGET_SITE"
fi

# For live deploys or theme-only deploys, directory must exist
if [ "$IS_TEST_DEPLOY" = false ] && [[ ! -d $deploy_directory ]]; then
    echo "ERROR: Deploy directory $deploy_directory does not exist."
    exit 1
fi

# Ensure public_html directory exists
if [[ ! -d "/var/www/html/$TARGET_SITE/public_html" ]]; then
    echo "Creating public_html directory..."
    mkdir -p "/var/www/html/$TARGET_SITE/public_html"
fi

# CREATE ADDITIONAL SUBDIRECTORIES IF NEEDED (test deploys only)
if [ "$IS_TEST_DEPLOY" = true ]; then
    for dir in logs static_files uploads storage config; do
        if [[ ! -d "/var/www/html/$TARGET_SITE/$dir" ]]; then
            echo "Creating $dir directory..."
            mkdir -p "/var/www/html/$TARGET_SITE/$dir"
        fi
    done
    
    # COPY DATABASE FROM LIVE SITE TO TEST SITE
    echo "Copying database from $LIVE_SITE to $TARGET_SITE..."
    if [[ -f "../sysadmin_tools/copy_database.sh" ]]; then
        ../sysadmin_tools/copy_database.sh "$LIVE_SITE" "$TARGET_SITE"
        if [ $? -ne 0 ]; then
            echo "ERROR: Database copy failed. Aborting deploy."
            exit 1
        fi
        echo "Database copy successful."
        # The copy is owned by whatever owned the source (createdb -T keeps
        # ownership): the target site's own role takes it over, with the
        # target's config pointed at that role (mail_access_hardening WP4).
        if [[ -f "./site_db_role.sh" ]] && [[ -f "/var/www/html/$TARGET_SITE/config/Globalvars_site.php" ]]; then
            echo "Giving $TARGET_SITE its own database role..."
            if ! ./site_db_role.sh "$TARGET_SITE" --db-name "$TARGET_SITE"; then
                echo "ERROR: site_db_role.sh failed for $TARGET_SITE. Aborting deploy."
                exit 1
            fi
        fi
    else
        echo "ERROR: ../sysadmin_tools/copy_database.sh not found. Aborting deploy."
        exit 1
    fi
fi

# DEPLOYMENT OPERATIONS START HERE - Set flag for rollback system
DEPLOYMENT_STARTED=true

# Remove old theme/plugin directories if they exist
if [[ -d "/var/www/html/$TARGET_SITE/theme" ]]; then
    echo "Removing old theme directory: /var/www/html/$TARGET_SITE/theme"
    rm -rf "/var/www/html/${TARGET_SITE:?}/theme"
fi
if [[ -d "/var/www/html/$TARGET_SITE/plugins" ]]; then
    echo "Removing old plugins directory: /var/www/html/$TARGET_SITE/plugins"
    rm -rf "/var/www/html/${TARGET_SITE:?}/plugins"
fi
if [[ -d "/var/www/html/$TARGET_SITE/theme_stage" ]]; then
    echo "Removing old theme_stage directory: /var/www/html/$TARGET_SITE/theme_stage"
    rm -rf "/var/www/html/${TARGET_SITE:?}/theme_stage"
fi
if [[ -d "/var/www/html/$TARGET_SITE/plugins_stage" ]]; then
    echo "Removing old plugins_stage directory: /var/www/html/$TARGET_SITE/plugins_stage"
    rm -rf "/var/www/html/${TARGET_SITE:?}/plugins_stage"
fi

# CLEAR THE STAGING FOLDER AND RECREATE
rm -rf "/var/www/html/${TARGET_SITE:?}/public_html_stage"
mkdir /var/www/html/$TARGET_SITE/public_html_stage

# CLONE THE REPO DIRECTLY INTO staging directory
verbose_echo "Cloning repository: $REPO_URL"
if [ "$VERBOSE" = true ]; then
    git clone --no-checkout "$REPO_URL" /var/www/html/$TARGET_SITE/public_html_stage
else
    git clone --quiet --no-checkout "$REPO_URL" /var/www/html/$TARGET_SITE/public_html_stage
fi

# MOVE INTO THE CLONED DIRECTORY
cd /var/www/html/$TARGET_SITE/public_html_stage || exit 1

# SPARSE CHECKOUT: Only extract public_html/ directory
verbose_echo "Configuring sparse checkout for public_html directory"
git config core.sparseCheckout true
git sparse-checkout init --cone
git sparse-checkout set public_html

# CHECKOUT THE MAIN BRANCH
verbose_echo "Checking out main branch"
if [ "$VERBOSE" = true ]; then
    git checkout main
else
    git checkout --quiet main
fi

# MOVE public_html CONTENTS TO ROOT OF STAGING DIRECTORY
verbose_echo "Moving public_html contents to staging root"
shopt -s dotglob
mv public_html/* . 2>/dev/null || true
rmdir public_html
shopt -u dotglob

rm -rf .git
echo "✓ Repository cloned and updated to latest version"

# MIGRATE CACHE DIRECTORY OUT OF PUBLIC_HTML (if it exists)
if [[ -d "/var/www/html/$TARGET_SITE/public_html/cache" ]]; then
    verbose_echo "Migrating cache directory out of public_html..."

    # Check if cache already exists at site root level
    if [[ -d "/var/www/html/$TARGET_SITE/cache" ]]; then
        verbose_echo "Cache directory already exists at site root - merging with public_html cache..."
        # Merge the two cache directories (public_html cache takes precedence)
        if ! cp -a /var/www/html/$TARGET_SITE/public_html/cache/. /var/www/html/$TARGET_SITE/cache/; then
            echo "ERROR: Failed to merge cache directories. This is likely a permissions issue."
            echo "Try running: sudo chown -R www-data:www-data /var/www/html/$TARGET_SITE/public_html/cache"
            echo "Then run deployment again."
            exit 1
        fi
        # Remove the old cache from public_html
        if ! rm -rf "/var/www/html/${TARGET_SITE:?}/public_html/cache"; then
            echo "ERROR: Failed to remove cache directory from public_html after merge."
            echo "Permissions issue - deployment aborted."
            exit 1
        fi
        verbose_echo "✓ Cache merged and public_html cache removed"
    else
        # Move cache directory to site root
        verbose_echo "Moving cache from public_html to site root..."
        if ! mv /var/www/html/$TARGET_SITE/public_html/cache /var/www/html/$TARGET_SITE/cache; then
            echo "ERROR: Failed to move cache directory from public_html to site root."
            echo "This is likely a permissions issue."
            echo "Try running: sudo chown -R www-data:www-data /var/www/html/$TARGET_SITE/public_html/cache"
            echo "Then run deployment again."
            exit 1
        fi
        verbose_echo "✓ Cache directory migrated successfully"
    fi
else
    verbose_echo "No cache directory in public_html to migrate"
fi

# BACKUP CURRENT DEPLOYMENT TO LAST (ATOMIC OPERATION)
verbose_echo "Creating atomic backup of current deployment..."
rm -rf "/var/www/html/${TARGET_SITE:?}/public_html_last"
mkdir -p /var/www/html/$TARGET_SITE/public_html_last

if [[ -d /var/www/html/$TARGET_SITE/public_html ]] && [[ "$(ls -A /var/www/html/$TARGET_SITE/public_html 2>/dev/null)" ]]; then
    # Use cp -a to preserve all attributes and copy hidden files
    verbose_echo "Backing up existing public_html to public_html_last..."
    if ! cp -a /var/www/html/$TARGET_SITE/public_html/. /var/www/html/$TARGET_SITE/public_html_last/; then
        echo "ERROR: Failed to create backup of current deployment. Aborting."
        echo "Cannot proceed with deployment if backup fails."
        exit 1
    fi

    # Verify backup was created successfully
    if [[ ! -d /var/www/html/$TARGET_SITE/public_html_last ]] || [[ -z "$(ls -A /var/www/html/$TARGET_SITE/public_html_last 2>/dev/null)" ]]; then
        echo "ERROR: Backup verification failed - backup directory is empty. Aborting."
        exit 1
    fi

    # The maintenance_scripts this run replaces, kept with the code they belong to
    if ! keep_previous_maintenance_scripts "/var/www/html/$TARGET_SITE" "/var/www/html/$TARGET_SITE/public_html_last"; then
        echo "ERROR: Failed to keep the current maintenance_scripts for a rollback. Aborting."
        exit 1
    fi
    BACKUP_MADE=true

    verbose_echo "✓ Backup created successfully"

    # Now safe to clear public_html for new deployment
    verbose_echo "Clearing public_html for new deployment..."
    if ! rm -rf "/var/www/html/${TARGET_SITE:?}/public_html/"*; then
        echo "ERROR: Failed to clear public_html. Aborting."
        echo "Backup preserved at public_html_last"
        exit 1
    fi

    # Also remove hidden files
    if ! rm -rf "/var/www/html/${TARGET_SITE:?}/public_html/".[!.]* 2>/dev/null; then
        # This may fail if no hidden files exist - that's ok
        verbose_echo "No hidden files to remove (or permission denied)"
    fi

    verbose_echo "✓ public_html cleared for new deployment"
else
    verbose_echo "No existing deployment to backup (fresh install)"
fi

# DOWNLOAD MAINTENANCE SCRIPTS FROM JOINERY REPOSITORY
# Note: Themes and plugins are now included in public_html/ sparse checkout above
if ! deploy_maintenance_scripts "$TARGET_SITE"; then
    echo "ERROR: Maintenance scripts download failed. Aborting deployment."
    exit 1
fi

# UPDATE INSTALLED THEMES AND PLUGINS (update-only model)
# Uses pure bash implementation for reliability during deployment
verbose_echo "Updating installed themes and plugins from staging..."
if ! update_installed_themes_plugins "$TARGET_SITE"; then
    echo "ERROR: Failed to update themes and plugins"
    exit 1
fi

# RUN PRE-DEPLOYMENT TESTS ON STAGING
echo "Running pre-deployment tests on staging environment..."

# PHP SYNTAX VALIDATION ON STAGING (using DeploymentHelper)
verbose_echo "Validating PHP syntax on staging files..."
php_validation_output=$(php -r "
    require_once('/var/www/html/$TARGET_SITE/public_html_stage/includes/PathHelper.php');
    require_once(PathHelper::getIncludePath('includes/DeploymentHelper.php'));

    \$result = DeploymentHelper::validatePHPSyntax('/var/www/html/$TARGET_SITE/public_html_stage');

    if (!\$result['success']) {
        echo 'ERRORS_FOUND:' . count(\$result['errors']) . ':' . \$result['files_checked'] . PHP_EOL;
        foreach (\$result['errors'] as \$error) {
            echo 'ERROR:' . \$error['file'] . ':' . \$error['line'] . ':' . \$error['message'] . PHP_EOL;
        }
        exit(1);
    } else {
        echo 'SUCCESS:' . \$result['files_checked'];
        exit(0);
    }
" 2>&1)
php_validation_exit=$?

if [ $php_validation_exit -ne 0 ]; then
    # Parse error output
    error_count=$(echo "$php_validation_output" | grep "^ERRORS_FOUND:" | cut -d: -f2)
    files_checked=$(echo "$php_validation_output" | grep "^ERRORS_FOUND:" | cut -d: -f3)

    echo "$php_validation_output" | grep "^ERROR:" | while IFS=: read -r prefix file line message; do
        echo "SYNTAX ERROR in: $file (line $line)"
        echo "  $message"
    done

    handle_test_failure "$error_count PHP syntax errors found in staging." "/var/www/html/$TARGET_SITE/public_html_stage"
    if [ $? -eq 1 ]; then
        exit 1
    fi
else
    files_checked=$(echo "$php_validation_output" | grep "^SUCCESS:" | cut -d: -f2)
    verbose_echo "✓ PHP syntax validation passed ($files_checked files checked)"
fi

# APPLICATION BOOTSTRAP TEST ON STAGING (using DeploymentHelper)
if [ "$FAST_MODE" = true ]; then
    echo "⚡ Fast mode: Skipping bootstrap test"
else
verbose_echo "Testing application bootstrap on staging..."
bootstrap_output=$(php -r "
    require_once('/var/www/html/$TARGET_SITE/public_html_stage/includes/PathHelper.php');
    require_once(PathHelper::getIncludePath('includes/DeploymentHelper.php'));

    \$result = DeploymentHelper::testBootstrap('/var/www/html/$TARGET_SITE/public_html_stage');

    if (!\$result['success']) {
        echo 'ERRORS_FOUND:' . count(\$result['errors']) . PHP_EOL;
        foreach (\$result['errors'] as \$error) {
            echo 'ERROR:' . \$error['type'] . ':' . \$error['message'] . PHP_EOL;
        }
        exit(1);
    } else {
        echo 'SUCCESS';
        exit(0);
    }
" 2>&1)
bootstrap_exit_code=$?

if [ $bootstrap_exit_code -ne 0 ]; then
    # Parse error output
    error_count=$(echo "$bootstrap_output" | grep "^ERRORS_FOUND:" | cut -d: -f2)

    echo ""
    echo "========================================="
    echo "BOOTSTRAP TEST FAILED"
    echo "========================================="
    echo "ERROR: Application bootstrap test failed in staging."
    echo ""

    echo "$bootstrap_output" | grep "^ERROR:" | while IFS=: read -r prefix type message; do
        echo "  [$type] $message"
    done

    echo ""
    echo "DEBUGGING: Staging directory preserved at: /var/www/html/$TARGET_SITE/public_html_stage"
    echo "========================================="

    handle_test_failure "Application bootstrap test failed in staging." "/var/www/html/$TARGET_SITE/public_html_stage"
    if [ $? -eq 1 ]; then
        exit 1
    fi
else
    verbose_echo "✓ Application bootstrap test passed on staging"
fi
fi  # End of FAST_MODE check for bootstrap test

echo "✓ All pre-deployment tests passed on staging"

# DO THE MAIN CODE DEPLOY (with themes and plugins already in staging)
echo "✓ Deploying application code..."
cd /var/www/html/$TARGET_SITE/public_html_stage || {
    echo "ERROR: Could not change to staging directory"
    exit 1
}

file_count=0
for item in *; do
    verbose_echo "  Copying $item..."
    cp -r "$item" "/var/www/html/$TARGET_SITE/public_html/" || {
        echo "ERROR: Failed to copy $item"
        exit 1
    }
    ((file_count++))
done
cd - > /dev/null
echo "✓ Deployed $file_count components to public_html"

# Directory validation already performed during staging

# FIX PERMISSIONS AFTER DEPLOYMENT
verbose_echo "✓ Fixing permissions after deployment..."
fix_permissions "$TARGET_SITE"

# CHECK AND INSTALL COMPOSER DEPENDENCIES IF NEEDED
/usr/bin/php /var/www/html/$TARGET_SITE/public_html/utils/composer_install_if_needed.php
returnvalue=$?

if [[ "$returnvalue" != 0 ]]; then
    echo "ERROR: Composer dependency setup failed."

    # Check if rollback is disabled
    if [ "$DISABLE_ROLLBACK" = true ]; then
        echo "ROLLBACK DISABLED: Keeping current deployment in place for debugging."
        echo "Manual intervention required to fix composer dependencies."
        exit 1
    fi

    # The previous version is put back by the exit trap (cleanup_and_rollback),
    # which says so when this run has none to put back.
    exit 1
else
    echo "✓ Composer dependencies validated/installed successfully"
fi

# Check if update_database.php exists
if [[ ! -f /var/www/html/$TARGET_SITE/public_html/utils/update_database.php ]]; then
    echo "ERROR: /var/www/html/$TARGET_SITE/public_html/utils/update_database.php does not exist."
    echo "DEBUGGING: Staging directory preserved at: /var/www/html/$TARGET_SITE/public_html_stage"
    echo "DEBUGGING: You can examine the staged files to understand what was deployed."
    
    # Check if rollback is disabled
    if [ "$DISABLE_ROLLBACK" = true ]; then
        echo "ROLLBACK DISABLED: Keeping current deployment in place for debugging."
        echo "Manual intervention required to fix the missing update_database.php file."
        exit 1
    fi
    
    # The previous version is put back by the exit trap (cleanup_and_rollback),
    # which says so when this run has none to put back.
    exit 1
fi

# As the web user when this script is root: update_database loads the code of
# every active plugin, and root does not run plugin code. With a clean
# environment: root's is not the web user's to read.
DATABASE_UPDATE_STARTED=true
AS_WEB_USER=()
if [ "$EUID" -eq 0 ]; then
    AS_WEB_USER=(runuser -u www-data -- env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin HOME=/var/www LANG=C.UTF-8)
fi
if [ "$VERBOSE" = true ]; then
    (cd "/var/www/html/$TARGET_SITE/public_html" && "${AS_WEB_USER[@]}" /usr/bin/php /var/www/html/$TARGET_SITE/public_html/utils/update_database.php --upgrade --verbose)
else
    (cd "/var/www/html/$TARGET_SITE/public_html" && "${AS_WEB_USER[@]}" /usr/bin/php /var/www/html/$TARGET_SITE/public_html/utils/update_database.php --upgrade)
fi
returnvalue=$?

if [[ "$returnvalue" != 0 ]]; then
    echo "ERROR: Database update failed."
    echo "DEBUGGING: Staging directory preserved at: /var/www/html/$TARGET_SITE/public_html_stage"
    echo "DEBUGGING: You can examine the staged files to understand what was deployed."
    exit 1
fi

# MODEL TESTS ON DEPLOYED CODE (after migrations and composer install)
if [ "$FAST_MODE" = true ]; then
    echo "⚡ Fast mode: Skipping model tests"
else
verbose_echo "Running model tests on deployed code..."
model_test_output=$(php -r "
    \$_SERVER['DOCUMENT_ROOT'] = '/var/www/html/$TARGET_SITE/public_html';
    chdir('/var/www/html/$TARGET_SITE/public_html');

    // Set output buffering to capture any output
    ob_start();

    // Include the model test runner
    try {
        include 'tests/models/run_all.php';
        \$output = ob_get_contents();
        ob_end_clean();

        // Check for test failures in output
        if (strpos(\$output, 'FAIL') !== false || strpos(\$output, 'ERROR') !== false) {
            echo \"Model test output:\n\";
            echo \$output;
            echo \"\nModel tests failed - check output for details\";
            exit(1);
        }

        echo 'Model tests completed successfully';
    } catch (Exception \$e) {
        ob_end_clean();
        echo 'Model test error: ' . \$e->getMessage();
        exit(1);
    } catch (Error \$e) {
        ob_end_clean();
        echo 'Model test fatal error: ' . \$e->getMessage();
        exit(1);
    }
" 2>&1)
model_test_exit_code=$?

if [ $model_test_exit_code -ne 0 ]; then
    echo ""
    echo "========================================="
    echo "MODEL TESTS FAILED"
    echo "========================================="
    echo "ERROR: Model tests failed on deployed code."
    echo ""
    echo "$model_test_output"
    echo ""

    # Check if rollback is disabled
    if [ "$DISABLE_ROLLBACK" = true ]; then
        echo "ROLLBACK DISABLED: Keeping current deployment in place for debugging."
        echo "Manual intervention required to fix model test failures."
        exit 1
    fi

    # The previous version is put back by the exit trap (cleanup_and_rollback),
    # which says so when this run has none to put back.
    exit 1
else
    verbose_echo "✓ Model tests passed on deployed code"
fi
fi  # End of FAST_MODE check for model tests

# PHP syntax validation and plugin loading tests now run on staging before deployment

# Bootstrap test now runs on staging before deployment

# CLEANUP: Remove staging directory after successful deployment ONLY
verbose_echo "Cleaning up staging directory..."
rm -rf "/var/www/html/${TARGET_SITE:?}/public_html_stage"

# CLEANUP: Remove backup directory after successful deployment
verbose_echo "Cleaning up backup directory..."
if [[ -d "/var/www/html/$TARGET_SITE/public_html_last" ]]; then
    rm -rf "/var/www/html/${TARGET_SITE:?}/public_html_last"
    verbose_echo "Removed backup directory: public_html_last"
else
    verbose_echo "No backup directory to clean up"
fi

# CLEANUP: Remove old failed deployment directories after successful deployment
verbose_echo "Cleaning up old failed deployment directories..."
failed_dirs_count=0
for failed_dir in /var/www/html/$TARGET_SITE/public_html_failed_*; do
    if [[ -d "$failed_dir" ]]; then
        verbose_echo "Removing old failed deployment: $(basename "$failed_dir")"
        rm -rf "${failed_dir:?}"
        ((failed_dirs_count++))
    fi
done

if [[ $failed_dirs_count -eq 0 ]]; then
    verbose_echo "No failed deployment directories to clean up"
else
    verbose_echo "Removed $failed_dirs_count failed deployment directories"
fi

# Calculate and display deployment hash
DEPLOY_HASH=$(calculate_deployment_hash "/var/www/html/$TARGET_SITE/public_html")
echo ""
echo "========================================="
echo "DEPLOYMENT HASH: $DEPLOY_HASH"
echo "========================================="
echo "Use this hash to verify sites are in sync."
echo "Compare with other sites using:"
echo "  find /var/www/html/$TARGET_SITE/public_html -type f \\( -name '*.php' -o -name '*.js' -o -name '*.css' \\) -print0 | sort -z | xargs -0 cat | md5sum"

# DEPLOYMENT COMPLETED SUCCESSFULLY
DEPLOYMENT_SUCCESS=true