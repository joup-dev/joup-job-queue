#!/usr/bin/env pwsh
#Requires -Version 7.0
param(
    [ValidateNotNullOrEmpty()]
    [string]$PluginDirectory = (Join-Path $PSScriptRoot "plugin"),

    [ValidateNotNullOrEmpty()]
    [Alias("TempDir")]
    [string]$BuildDir = ".",

    [ValidateNotNullOrEmpty()]
    [Alias("DistDir")]
    [string]$PackageDir = "."
)

& (Join-Path $PSScriptRoot "tools/build.ps1") -PluginDirectory $PluginDirectory -BuildDir $BuildDir -PackageDir $PackageDir
