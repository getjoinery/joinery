; Joinery Local AI for Windows: a per-user installer. Built by build.ps1,
; which passes VERSION, VERSION_NUMERIC, BINDIR, ICON and OUTFILE
; (specs/joinery_local_ai_windows.md W12, specs/local_ai_app_on_its_own.md).
;
; Per-user throughout, so installing needs no administrator: the program goes
; to %LOCALAPPDATA%\Programs\Joinery Local AI; the Start menu entry, the logon
; entry (HKCU Run, value JoineryLocalAI) and the Apps & Features entry all live
; under the current user. The installer is small: the app downloads its pinned
; Ollama and the model itself into %LOCALAPPDATA%\Joinery Local AI.
;
; Uninstalling stops the app (Ollama ends with it: it runs in the app's job
; object), leaves every site it is paired with (`--unpair`, which also
; deletes the credential from Credential Manager), and deletes the program, every entry,
; and %LOCALAPPDATA%\Joinery Local AI: Ollama and the model, up to 32 GB. The
; one thing outside the user's own is the firewall rule the app makes when other
; computers are let in (sync/jla/src/others.rs): removing it asks for an
; administrator, and a silent uninstall that is not one leaves it.

Unicode true
ManifestDPIAware true
RequestExecutionLevel user
; Stored as it is, so that a virus scanner sees the program inside. Packed into
; one LZMA block, Microsoft Defender took this installer for a trojan
; (Bearfoos.A!ml, a guess by its model) while it passed the program itself.
SetCompress off
; A file that cannot be written stops the installer rather than being skipped.
AllowSkipFiles off

!include MUI2.nsh
!include LogicLib.nsh
!include x64.nsh
!include FileFunc.nsh

!define APP_NAME "Joinery Local AI"
!define PUBLISHER "Joinery"
!define APP_EXE "joinery-local-ai.exe"
!define UNINST_KEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\JoineryLocalAI"
!define RUN_KEY "Software\Microsoft\Windows\CurrentVersion\Run"
!define RUN_VALUE "JoineryLocalAI"

Name "${APP_NAME}"
OutFile "${OUTFILE}"
InstallDir "$LOCALAPPDATA\Programs\${APP_NAME}"
BrandingText "${APP_NAME} ${VERSION}"

VIProductVersion "${VERSION_NUMERIC}.0"
VIAddVersionKey "ProductName" "${APP_NAME}"
VIAddVersionKey "ProductVersion" "${VERSION}"
VIAddVersionKey "FileVersion" "${VERSION}"
VIAddVersionKey "CompanyName" "${PUBLISHER}"
VIAddVersionKey "FileDescription" "${APP_NAME} ${VERSION} (x64) setup"
VIAddVersionKey "LegalCopyright" "${PUBLISHER}"

!ifdef SIGN_COMMAND
  ; The uninstaller is written while the installer is compiled, so it is
  ; signed here, from inside makensis; build.ps1 signs the installer itself.
  !uninstfinalize '"${SIGN_COMMAND}" "%1"' = 0
!endif

; The app icon jla's build.rs draws from sync/packaging/icons/joinery-local-ai.svg.
!define MUI_ICON "${ICON}"
!define MUI_UNICON "${ICON}"
!define MUI_ABORTWARNING
!define MUI_FINISHPAGE_RUN "$INSTDIR\${APP_EXE}"
!define MUI_FINISHPAGE_RUN_TEXT "Start ${APP_NAME}"
!insertmacro MUI_PAGE_WELCOME
!insertmacro MUI_PAGE_INSTFILES
!insertmacro MUI_PAGE_FINISH
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES
!insertmacro MUI_LANGUAGE "English"

Function .onInit
  ; The Ollama the app runs is an x64 build, which a Windows on ARM PC would
  ; only emulate. /TESTONARM lets the development VM (Windows on ARM, running
  ; x64 programs through emulation) install it.
  ${If} ${IsNativeARM64}
    ${GetParameters} $0
    ClearErrors
    ${GetOptions} $0 "/TESTONARM" $1
    ${If} ${Errors}
      MessageBox MB_ICONSTOP "${APP_NAME} needs a PC with an x64 processor. This PC has an ARM processor." /SD IDOK
      Abort
    ${EndIf}
  ${EndIf}
FunctionEnd

; Wait until $R9 can be opened for writing: until the copy running from this
; file has exited. Up to 30 seconds; sets $R8 to "ok" or "busy".
!macro WAIT_UNTIL_FREE_FUNC un
Function ${un}WaitUntilFree
  StrCpy $R7 0
  ${Do}
    ${IfNot} ${FileExists} "$R9"
      StrCpy $R8 "ok"
      Return
    ${EndIf}
    ClearErrors
    FileOpen $R6 "$R9" a
    ${IfNot} ${Errors}
      FileClose $R6
      StrCpy $R8 "ok"
      Return
    ${EndIf}
    IntOp $R7 $R7 + 1
    ${If} $R7 >= 60
      StrCpy $R8 "busy"
      Return
    ${EndIf}
    Sleep 500
  ${Loop}
FunctionEnd
!macroend
!insertmacro WAIT_UNTIL_FREE_FUNC ""
!insertmacro WAIT_UNTIL_FREE_FUNC "un."

; Was the app running (its file in use)? Sets $WasRunning to "1" or "0".
Var WasRunning

; Stop this user's running copy. The app holds no state a stop can damage:
; a model download resumes, and a job in progress is failed by the site and
; can be retried. Ending the app ends Ollama with it (the job object).
!macro StopRunning un
  StrCpy $WasRunning "0"
  ${If} ${FileExists} "$INSTDIR\${APP_EXE}"
    ClearErrors
    FileOpen $R6 "$INSTDIR\${APP_EXE}" a
    ${If} ${Errors}
      StrCpy $WasRunning "1"
    ${Else}
      FileClose $R6
    ${EndIf}
  ${EndIf}
  ; Only this user's copy. Read at run time: `$%USERNAME%` would be the name
  ; of whoever compiled the installer.
  ExpandEnvStrings $1 "%USERNAME%"
  nsExec::Exec 'taskkill /F /IM "${APP_EXE}" /FI "USERNAME eq $1"'
  Pop $0
  StrCpy $R9 "$INSTDIR\${APP_EXE}"
  Call ${un}WaitUntilFree
  ${If} $R8 != "ok"
    MessageBox MB_ICONSTOP "${APP_NAME} is still running and could not be stopped. Quit it from its icon's menu and run this again." /SD IDOK
    Abort
  ${EndIf}
!macroend

Section "Install"
  !insertmacro StopRunning ""

  SetOutPath "$INSTDIR"
  File "${BINDIR}\${APP_EXE}"
  WriteUninstaller "$INSTDIR\uninstall.exe"

  CreateShortcut "$SMPROGRAMS\${APP_NAME}.lnk" "$INSTDIR\${APP_EXE}" "" "$INSTDIR\${APP_EXE}" 0 SW_SHOWNORMAL "" "${APP_NAME}"
  ; At logon its window stays shut.
  WriteRegStr HKCU "${RUN_KEY}" "${RUN_VALUE}" '"$INSTDIR\${APP_EXE}" --at-login'

  WriteRegStr HKCU "${UNINST_KEY}" "DisplayName" "${APP_NAME}"
  WriteRegStr HKCU "${UNINST_KEY}" "DisplayVersion" "${VERSION}"
  WriteRegStr HKCU "${UNINST_KEY}" "Publisher" "${PUBLISHER}"
  WriteRegStr HKCU "${UNINST_KEY}" "DisplayIcon" "$INSTDIR\${APP_EXE}"
  WriteRegStr HKCU "${UNINST_KEY}" "InstallLocation" "$INSTDIR"
  WriteRegStr HKCU "${UNINST_KEY}" "UninstallString" '"$INSTDIR\uninstall.exe"'
  WriteRegStr HKCU "${UNINST_KEY}" "QuietUninstallString" '"$INSTDIR\uninstall.exe" /S'
  WriteRegDWORD HKCU "${UNINST_KEY}" "NoModify" 1
  WriteRegDWORD HKCU "${UNINST_KEY}" "NoRepair" 1
  SectionGetSize 0 $0
  WriteRegDWORD HKCU "${UNINST_KEY}" "EstimatedSize" $0

  ; A silent upgrade starts again what it stopped; an interactive one offers
  ; "Start Joinery Local AI" on its finish page.
  ${If} ${Silent}
  ${AndIf} $WasRunning == "1"
    Exec '"$INSTDIR\${APP_EXE}" --at-login'
  ${EndIf}
SectionEnd

Section "Uninstall"
  !insertmacro StopRunning "un."

  ; Leave every site and delete the credential. With the app stopped, this is
  ; the only copy running, so it is not turned away as a second one.
  ${If} ${FileExists} "$INSTDIR\${APP_EXE}"
    nsExec::Exec '"$INSTDIR\${APP_EXE}" --unpair'
    Pop $0
  ${EndIf}

  nsExec::Exec '"$SYSDIR\netsh.exe" advfirewall firewall show rule name="${APP_NAME}"'
  Pop $0
  ${If} $0 == "0"
    ${If} ${Silent}
      nsExec::Exec '"$SYSDIR\netsh.exe" advfirewall firewall delete rule name="${APP_NAME}"'
      Pop $0
    ${Else}
      ExecShellWait "runas" "$SYSDIR\netsh.exe" 'advfirewall firewall delete rule name="${APP_NAME}"' SW_HIDE
    ${EndIf}
  ${EndIf}

  DeleteRegValue HKCU "${RUN_KEY}" "${RUN_VALUE}"
  Delete "$SMPROGRAMS\${APP_NAME}.lnk"
  Delete "$INSTDIR\${APP_EXE}"
  Delete "$INSTDIR\uninstall.exe"
  RMDir "$INSTDIR"
  ; Ollama, the model, the settings and the logs.
  RMDir /r "$LOCALAPPDATA\${APP_NAME}"

  DeleteRegKey HKCU "${UNINST_KEY}"
SectionEnd
