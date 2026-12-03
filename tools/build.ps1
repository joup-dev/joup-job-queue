#!/usr/bin/env pwsh
#Requires -Version 7.0
<#
.SYNOPSIS
Build an installable WordPress plugin ZIP from one local checkout.
.DESCRIPTION
PluginDirectory is the source to package. Its main PHP file declares Plugin Slug.
BuildDir and PackageDir default to the current working directory. Relative paths are
resolved against that directory. Temporary files go in BuildDir/build/<plugin-slug>.
ZIPs are written to PackageDir/package/<plugin-slug>-<version>.zip.
Copyright John Upchurch. See the packaged plugin's license for its terms.
#>
param(
    [Parameter(Mandatory)]
    [ValidateNotNullOrEmpty()]
    [string]$PluginDirectory,

    [ValidateNotNullOrEmpty()]
    [Alias("TempDir")]
    [string]$BuildDir = ".",

    [ValidateNotNullOrEmpty()]
    [Alias("DistDir")]
    [string]$PackageDir = "."
)

$ErrorActionPreference = "Stop"
$workingDirectory = (Get-Location).ProviderPath
$sourceDirectory = Get-Item -LiteralPath $PluginDirectory
if (-not $sourceDirectory.PSIsContainer) {
    throw "PluginDirectory must be a directory: $PluginDirectory"
}
$source = $sourceDirectory.FullName

Write-Host "Checking WordPress metadata in $source"
$pluginFiles = @(Get-ChildItem -LiteralPath $source -File -Filter "*.php" | Where-Object {
    $header = (Get-Content -LiteralPath $_.FullName -TotalCount 80) -join "`n"
    $header -match '(?im)^\s*(?:\*\s*)?Plugin Name:\s*\S'
})
if ($pluginFiles.Count -ne 1) {
    throw "Expected one PHP entry point with a WordPress plugin header in $source."
}
$mainFile = $pluginFiles[0].FullName
$header = (Get-Content -LiteralPath $mainFile -TotalCount 80) -join "`n"
$textDomain = [regex]::Match($header, '(?im)^\s*(?:\*\s*)?Text Domain:[ \t]*([^\r\n]+)').Groups[1].Value.Trim()
$slug = [regex]::Match($header, '(?im)^\s*(?:\*\s*)?Plugin Slug:[ \t]*([^\r\n]+)').Groups[1].Value.Trim()
if ($slug -cnotmatch '^[a-z0-9]+(?:-[a-z0-9]+)*$') {
    throw "Missing or invalid Plugin Slug in $mainFile."
}
if (-not $textDomain) {
    Write-Warning "Missing Text Domain in $mainFile. WordPress defaults to '$slug' when installed in the '$slug' folder."
} elseif ($textDomain -cne $slug) {
    throw "Text Domain '$textDomain' does not match plugin slug '$slug' in $mainFile."
}
$expectedMainFile = "$slug.php"
if ($pluginFiles[0].Name -cne $expectedMainFile) {
    Write-Warning "Main PHP filename '$($pluginFiles[0].Name)' does not match plugin slug '$slug'. Expected '$expectedMainFile'."
}
$versionMatch = [regex]::Match($header, '(?im)^\s*(?:\*\s*)?Version:[ \t]*([^\r\n]+)')
$version = $versionMatch.Groups[1].Value.Trim()
if ($version -cnotmatch '^[0-9][A-Za-z0-9.+-]*$') {
    throw "Missing or invalid WordPress plugin version in $mainFile."
}
$constant = [regex]::Match((Get-Content -LiteralPath $mainFile -Raw),
    "define\(\s*'([A-Z0-9_]+_PLUGIN_VERSION)'\s*,\s*'([^']+)'\s*\)")
if ($constant.Success -and $version -cne $constant.Groups[2].Value) {
    throw "$slug version mismatch: plugin header is $version, but $($constant.Groups[1].Value) is $($constant.Groups[2].Value)."
}

$usesComposer = Test-Path -LiteralPath (Join-Path $source "composer.json") -PathType Leaf
if ($usesComposer) {
    if (-not (Test-Path -LiteralPath (Join-Path $source "vendor/autoload.php") -PathType Leaf)) {
        throw "Bundled Composer autoloader not found for $slug. Install the plugin dependencies first."
    }
    Get-Command composer -ErrorAction Stop | Out-Null
}

$resolvedBuildDir = Join-Path ([IO.Path]::GetFullPath($BuildDir, $workingDirectory)) "build"
$resolvedPackageDir = Join-Path ([IO.Path]::GetFullPath($PackageDir, $workingDirectory)) "package"
$stageRoot = Join-Path $resolvedBuildDir $slug

foreach ($protectedDirectory in @($source, $workingDirectory, $resolvedPackageDir)) {
    $relative = [IO.Path]::GetRelativePath($stageRoot, $protectedDirectory)
    $outsideWorkspace = [IO.Path]::IsPathRooted($relative) -or $relative -eq ".." -or
        $relative.StartsWith(".." + [IO.Path]::DirectorySeparatorChar)
    if (-not $outsideWorkspace) {
        throw "Temporary build directory $stageRoot overlaps $protectedDirectory."
    }
}
$buildDirectory = Get-Item -LiteralPath $resolvedBuildDir -Force -ErrorAction SilentlyContinue
if ($buildDirectory -and (-not $buildDirectory.PSIsContainer -or $buildDirectory.LinkType)) {
    throw "The build path must be a regular directory: $resolvedBuildDir"
}
$resolvedBuildDir, $resolvedPackageDir | ForEach-Object { [IO.Directory]::CreateDirectory($_) | Out-Null }

$excludes = @(
    ".git", ".github", ".gitignore", ".gitattributes", ".DS_Store",
    "build", "dist", "package", "packages", "build.sh", "build.ps1", "buildPkg.ps1", "buildEnv.ps1",
    "build.config.json", ".joup-build*.lock", ".joup-stage-*", ".joup-package-*.zip",
    "tests", "tmp", "private", ".env",
    ".env.*", ".idea", ".vscode", "AGENT.md", "AGENTS.md", "phpinfo.php"
)

# Copy eligible files into staging without descending into excluded directories.
function Copy-PackageContents {
    param([string]$From, [string]$To)

    foreach ($entry in Get-ChildItem -LiteralPath $From -Force) {
        if ($entry.FullName -eq $resolvedBuildDir -or $entry.FullName -eq $resolvedPackageDir -or
                $entry.FullName -eq $stageRoot) {
            continue
        }
        if ($excludes | Where-Object { $entry.Name -like $_ }) {
            Write-Host "  Skipping $([IO.Path]::GetRelativePath($source, $entry.FullName))"
            continue
        }
        if ($From -eq $source -and -not $entry.PSIsContainer -and ($entry.Name -eq "$slug.zip" -or $entry.Name -like "$slug-*.zip")) {
            continue
        }
        $target = Join-Path $To $entry.Name
        if ($entry.PSIsContainer -and -not $entry.LinkType) {
            [IO.Directory]::CreateDirectory($target) | Out-Null
            Copy-PackageContents $entry.FullName $target
        } else {
            Copy-Item -LiteralPath $entry.FullName -Destination $target -Force
        }
    }
}

# Prevent concurrent builds of the same slug from sharing a workspace.
$lock = [IO.File]::Open((Join-Path $resolvedBuildDir ".joup-build-$slug.lock"), "OpenOrCreate", "ReadWrite", "None")
$stageZip = Join-Path $resolvedPackageDir (".joup-package-" + [guid]::NewGuid().ToString("N") + ".zip")
$workspaceReady = $false
try {
    $workspace = Get-Item -LiteralPath $stageRoot -Force -ErrorAction SilentlyContinue
    if ($workspace -and $workspace.LinkType) {
        Write-Host "  Removing previous workspace link: $stageRoot"
        $workspace.Delete()
    } elseif ($workspace) {
        if (-not $workspace.PSIsContainer) {
            throw "The temporary build path must be a directory: $stageRoot"
        }
        Write-Host "  Removing previous workspace: $stageRoot"
        Remove-Item -LiteralPath $stageRoot -Recurse -Force
    }
    [IO.Directory]::CreateDirectory($stageRoot) | Out-Null
    $workspaceReady = $true
    Write-Host "Building $slug $version" -ForegroundColor Cyan
    Write-Host "  Copying runtime files to $stageRoot"
    Copy-PackageContents $source $stageRoot

    if ($slug -eq "amsas") {
        $fonts = Join-Path $stageRoot "vendor/mpdf/mpdf/ttfonts"
        if (Test-Path -LiteralPath $fonts -PathType Container) {
            Write-Host "  Removing bundled AMSAS mPDF fonts"
            Get-ChildItem -LiteralPath $fonts -Force | Remove-Item -Recurse -Force
        }
    }
    if ($usesComposer) {
        Write-Host "  Regenerating optimized Composer autoload files"
        Push-Location -LiteralPath $stageRoot
        try {
            composer dump-autoload --optimize --no-dev --no-scripts --no-interaction
            if ($LASTEXITCODE -ne 0) {
                throw "Composer autoload generation failed for $slug."
            }
        }
        finally {
            Pop-Location
        }
    }
    Get-ChildItem -LiteralPath $stageRoot -Recurse -File -Filter "composer.lock" |
        Remove-Item -Force

    $zipName = "$slug-$version.zip"
    $outputZip = Join-Path $resolvedPackageDir $zipName
    Write-Host "  Creating $zipName"
    Compress-Archive -LiteralPath $stageRoot -DestinationPath $stageZip
    Move-Item -LiteralPath $stageZip -Destination $outputZip -Force
    Write-Host "Package complete: $outputZip" -ForegroundColor Green
}
finally {
    try {
        if ($workspaceReady) {
            Write-Host "  Cleaning up temporary build files"
            Remove-Item -LiteralPath $stageRoot -Recurse -Force
        }
        if (Test-Path -LiteralPath $stageZip -PathType Leaf) {
            Remove-Item -LiteralPath $stageZip -Force
        }
    }
    finally {
        $lock.Dispose()
    }
}
