#include-once
#include "logFunctions.au3"

Func GetGameStatus()
	Local $downloadWin = WinExists("Downloading Scores from Packs")
	If $downloadWin Then
		Return "DOWNLOAD"
	EndIf
	Local $win = WinGetHandle("LaserMaxx EVO-5 Console")
	Local $music = ControlGetText($win, "", 349)
	If StringInStr($music, "standby", 0) > 0 Or StringInStr($music, "gameover", 0) > 0 Then
		Return "STANDBY"
	ElseIf StringInStr($music, "armed", 0) > 0 Then
		Return "ARMED"
	EndIf
	Return "PLAYING"
EndFunc

Func WinWaitActivate($title, $timeout = 5)
	If WinExists($title) = 0 Then
		;MsgBox($MB_ICONERROR, "Error", "Window does not exist " & $title)
		ErrorLog("Window does not exist " & $title, @ScriptName, @ScriptLineNumber)
        Return 0
	EndIf
	Local $hWin = WinGetHandle($title)
	If WinActive($hWin) Then
		Return $hWin
	EndIf
	If WinActivate($hWin) = 0 Then
		; Retry
		Sleep(200)
		If WinActivate($hWin) = 0 Then
			;MsgBox($MB_ICONERROR, "Error", "Cannot activate window " & $title)
			ErrorLog("Cannot activate window " & $title, @ScriptName, @ScriptLineNumber)
			Return $hWin
		EndIf
		If WinWaitActive($hWin, "", $timeout) = 0 Then
			;MsgBox($MB_ICONERROR, "Error", "Cannot activate window " & $title)
			ErrorLog("Win wait active window " & $title, @ScriptName, @ScriptLineNumber)
			Return $hWin
		EndIf
	EndIf
	Return $hWin
EndFunc

Func ClickButton($win, $ID)
	Local $hCtrl = ControlGetHandle($win, "", $ID)
	If $hCtrl = 0 Then
		; Retry
		Sleep(100)
		$hCtrl = ControlGetHandle($win, "", $ID)
		If $hCtrl = 0 Then
			;MsgBox($MB_ICONERROR, "Error", "Cannot find button")
			ErrorLog("Cannot find button " & $ID, @ScriptName, @ScriptLineNumber)
			Return False
		EndIf
	EndIf
	If ControlCommand($win, "", $hCtrl, "IsEnabled", "") = 0 Then
		; Retry
		Sleep(100)
		If ControlCommand($win, "", $hCtrl, "IsEnabled", "") = 0 Then
			;MsgBox($MB_ICONERROR, "Error", "Cannot click button")
			ErrorLog("Button is not enabled " & $ID, @ScriptName, @ScriptLineNumber)
			Return False
		EndIf
    EndIf
    If ControlClick($win, "", $hCtrl) = 0 Then
    	; Retry
    	Sleep(100)
    	If ControlClick($win, "", $hCtrl) = 0 Then
			;MsgBox($MB_ICONERROR, "Error", "Click failed")
			ErrorLog("Button click failed " & $ID, @ScriptName, @ScriptLineNumber)
			Return False
		EndIf
    EndIf
    Return True
EndFunc

; Whether a button can be pressed now. Logs nothing: in each control mode some buttons are always disabled.
Func IsButtonEnabled($win, $ID)
	Return ControlCommand($win, "", $ID, "IsEnabled", "") = 1
EndFunc

; The console's event list is the list view with two columns whose last row starts with a time with seconds
; (the list of warnings beside it has no seconds). Returns 0 when no list or more than one looks like that.
Func FindEventList($win)
	Local $found = 0
	For $i = 1 To 50
		Local $list = ControlGetHandle($win, "", "[CLASS:ListView20WndClass; INSTANCE:" & $i & "]")
		If $list = 0 Then ExitLoop
		Local $rows = ControlListView($win, "", $list, "GetItemCount")
		If $rows < 1 Or ControlListView($win, "", $list, "GetSubItemCount") <> 2 Then ContinueLoop
		If Not StringRegExp(ControlListView($win, "", $list, "GetText", $rows - 1, 0), "^\d{1,2}:\d\d:\d\d") Then ContinueLoop
		If $found Then Return 0
		$found = $list
	Next
	Return $found
EndFunc

; What the newest lines of the console's event list say about the game: "IDLE" (nothing is being played and no
; results wait), "ARMED" (set up, not started), "BUSY" (being set up, played, or its results not downloaded),
; "NONE" (none of the last lines says anything) or "" (the list cannot be found).
Func GetEventState($win)
	Local $list = FindEventList($win)
	If $list = 0 Then Return ""
	Local $last = ControlListView($win, "", $list, "GetItemCount") - 1
	Local $downloaded = False
	; "packs standby" does not end the reading: a console restarted during a game writes it next to its warning
	Local $standby = False
	For $i = $last To 0 Step -1
		If $last - $i >= 100 Then ExitLoop
		Local $text = ControlListView($win, "", $list, "GetText", $i, 1)
		Select
			Case StringRegExp($text, "(?i)appears to be running")
				Return "BUSY"
			Case StringRegExp($text, "(?i)^packs standby")
				$standby = True
			Case StringRegExp($text, "(?i)^game setup")
				If $standby Then Return "IDLE"
				Return "ARMED"
			Case StringRegExp($text, "(?i)^(setup game|game entry|play started|downloading scores)|spare packs added")
				If $standby Then Return "IDLE"
				Return "BUSY"
			Case StringRegExp($text, "(?i)^scores downloaded")
				$downloaded = True
			Case StringRegExp($text, "(?i)^play stopped")
				If $downloaded Or $standby Then Return "IDLE"
				Return "BUSY"
		EndSelect
	Next
	If $standby Then Return "IDLE"
	Return "NONE"
EndFunc