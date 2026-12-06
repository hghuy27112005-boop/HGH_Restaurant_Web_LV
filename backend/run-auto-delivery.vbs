Option Explicit

Dim shell
Dim fileSystem
Dim backendPath
Dim phpBinary
Dim exitCode

Set shell = CreateObject("WScript.Shell")
Set fileSystem = CreateObject("Scripting.FileSystemObject")

' Keep the scheduled command anchored to this checkout, not a developer-specific path.
backendPath = fileSystem.GetParentFolderName(WScript.ScriptFullName)
shell.CurrentDirectory = backendPath

' Set HGH_PHP_BINARY to an absolute PHP executable when PHP is not on PATH.
phpBinary = shell.ExpandEnvironmentStrings("%HGH_PHP_BINARY%")
If phpBinary = "%HGH_PHP_BINARY%" Then phpBinary = "php.exe"

exitCode = shell.Run("""" & phpBinary & """ artisan schedule:run --no-interaction", 0, True)
Set fileSystem = Nothing
Set shell = Nothing
WScript.Quit CInt(exitCode)
