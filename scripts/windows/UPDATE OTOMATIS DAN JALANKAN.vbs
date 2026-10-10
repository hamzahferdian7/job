Option Explicit

' Caption pembaruan: file ini dijalankan dari Fiber, lalu PS1 menyalin source
' teruji ke komputer mesin dan menyalakan agent lokal tanpa jendela.
Dim fileSystem, shell, sourceDirectory, powershellScript, command, exitCode
Dim localRoot, updateLog, agentLog, statusFile, statusText, attempt
Set fileSystem = CreateObject("Scripting.FileSystemObject")
Set shell = CreateObject("WScript.Shell")

sourceDirectory = fileSystem.GetParentFolderName(WScript.ScriptFullName)
powershellScript = fileSystem.BuildPath(sourceDirectory, "xc3000s.ps1")
If Not fileSystem.FileExists(powershellScript) Then WScript.Quit 2

command = "powershell.exe -NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File " & Chr(34) & powershellScript & Chr(34) & " -SyncToLocal"
exitCode = shell.Run(command, 0, True)

' Caption hasil: notifikasi kecil menggantikan console hitam dan membuka log
' hanya ketika update atau koneksi agent belum berhasil.
localRoot = "C:\RaytoolSoftware\XC3000S Monitor"
updateLog = fileSystem.BuildPath(localRoot, "debug\xc3000s-update.log")
agentLog = fileSystem.BuildPath(localRoot, "debug\xc3000s-agent.log")
statusFile = fileSystem.BuildPath(localRoot, ".state\xc3000s-agent-status.json")

If exitCode <> 0 Then
    MsgBox "Monitor gagal dijalankan. Log diagnosis akan dibuka.", vbCritical, "BCM Monitor XC3000S"
    OpenLog updateLog
    WScript.Quit exitCode
End If

For attempt = 1 To 6
    statusText = ReadText(statusFile)
    If InStr(1, statusText, Chr(34) & "server_status" & Chr(34) & ": " & Chr(34) & "TERHUBUNG" & Chr(34), vbTextCompare) > 0 And _
       InStr(1, statusText, Chr(34) & "connection_status" & Chr(34) & ": " & Chr(34) & "TERHUBUNG" & Chr(34), vbTextCompare) > 0 Then
        MsgBox "Monitor XC3000S sudah terhubung ke Dashboard.", vbInformation, "BCM Monitor XC3000S"
        WScript.Quit 0
    End If
    WScript.Sleep 1000
Next

MsgBox "Agent sudah dijalankan, tetapi koneksi XC atau Dashboard belum terhubung. Log diagnosis akan dibuka.", vbExclamation, "BCM Monitor XC3000S"
OpenLog agentLog
WScript.Quit 0

Function ReadText(path)
    On Error Resume Next
    Dim stream
    ReadText = ""
    If Not fileSystem.FileExists(path) Then Exit Function
    Set stream = fileSystem.OpenTextFile(path, 1, False)
    If Err.Number = 0 Then ReadText = stream.ReadAll
    If Not stream Is Nothing Then stream.Close
    Err.Clear
    On Error GoTo 0
End Function

Sub OpenLog(path)
    If fileSystem.FileExists(path) Then
        shell.Run "notepad.exe " & Chr(34) & path & Chr(34), 1, False
    End If
End Sub
