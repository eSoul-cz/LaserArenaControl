#include <GuiListView.au3>

#include "functions.au3"
#include "logFunctions.au3"

; This function should load configuration from 0000.game file, select the correct game mode and load the game
Func load($mode)
	; Save currently active window handle for later
	Local $activeWin = WinGetHandle("[ACTIVE]")

	; Activate the main window
	Local $win = WinWaitActivate("LaserMaxx EVO-5 Console")
	If $win = 0 Then
		ErrorLog("Cannot activate the main window for load", @ScriptName, @ScriptLineNumber)
		Return False
	EndIf

	; What the console was doing before the load: setting a game up ends a running one, so it has to have been idle
	Local $before = GetEventState($win)

	;Load 0000.game
	If ClickButton($win, "[ID:302]") = False Then ; Should open a new dialog window
		ErrorLog("Load game click failed", @ScriptName, @ScriptLineNumber)
		Return False
	EndIf
	Local $win2 = WinWait("Load game file", "", 20)
	If $win2 = 0 Then
		;MsgBox($MB_OK, "Error", "Waiting for Load game file window timed out")
		ErrorLog("Load game file window time out", @ScriptName, @ScriptLineNumber)
		Return False
	Endif
	If WinWaitActivate($win2) = 0 Then
		ErrorLog("Failed to activate the load window", @ScriptName, @ScriptLineNumber)
		Return False
	EndIf
	Sleep(200)

	ControlSetText($win2, "", "[CLASS:Edit; INSTANCE:1]", "C:\LaserMaxx\shared\games\0000.game")
	Sleep(200)
	; Click "Load" button, which should load the game config
	If ClickButton($win2, "[CLASS:Button; INSTANCE:1]") = False Then
		ErrorLog("Load game config click failed", @ScriptName, @ScriptLineNumber)
		Return False
	EndIf
	If WinWaitClose($win2, "", 10) = 0 Then
		;MsgBox($MB_OK, "Error", "Waiting for Load game file window timed out")
		ErrorLog("Load window close timeout", @ScriptName, @ScriptLineNumber)
		Return False
	Endif

	; Wait for all loading to finish
	Sleep(500)

	;Set mode
	$win = WinWaitActivate("LaserMaxx EVO-5 Console")
	If $win = 0 Then
		ErrorLog("Failed to reactivate the main window", @ScriptName, @ScriptLineNumber)
    	Return False
    EndIf
	Local $hListView = ControlGetHandle($win, "", "[CLASS:ListView20WndClass; INSTANCE:5]")
	If $hListView = 0 Then
		;MsgBox($MB_OK, "Error", "Cannot find game mode select")
		ErrorLog("Cannot find game mode select", @ScriptName, @ScriptLineNumber)
		Return False
	EndIf
	Local $iItemCnt = ControlListView($win, "", $hListView, "GetItemCount")

	Local $modeFound = False
	; Find a correct game mode in the ListView and select it
	For $i = 0 To $iItemCnt - 1
		Local $c = 0
		Local $sText = _GUICtrlListView_GetItemTextString($hListView, $i)
		If $sText = $mode Then
			ControlListView($win, "", $hListView, "Select", $i, $c)
			$modeFound = True
			ExitLoop
		EndIf
	Next

	If Not $modeFound Then
		;MsgBox($MB_OK, "Error", "Could not find mode: " & $mode)
		ErrorLog("Game mode cannot be found - " & $mode, @ScriptName, @ScriptLineNumber)
		Return False
	EndIf

	Sleep(200)

	;Set up the game
	SetUpGame($win, $before)

	; Wait for the game load process to end, otherwise the window will become active again after and the return to the previously active window will not work
	Sleep(6000)

	; Return to the previously active window
	; Doesn't matter if it fails
	WinActivate($activeWin)
	return True
EndFunc

; Presses "Run Script" (361, scripted control mode) or "Setup new game" (368, manual control mode).
; 361 is enabled only while the console stands by. 368 is enabled in manual mode in every state, also during play,
; and ends that game without asking. So before 368 the name of the music and the console's event list have to agree
; that nothing is being played, and the console must not have been playing before the load either.
; A game that cannot be set up is not a failed load: it stays loaded and is set up by hand.
Func SetUpGame($win, $before)
	Local $timer = TimerInit()
	Local $status, $state
	Local $allowedLastTime = False
	Do
		$status = GetGameStatus()
		If $status = "STANDBY" And IsButtonEnabled($win, 361) Then
			;Click - Run script
			If ClickButton($win, 361) Then DebugLog($g_logFile, "Pressed Run script (361)", @ScriptName, @ScriptLineNumber)
			Return
		EndIf
		$state = GetEventState($win)
		If MaySetUp($status, $before, $state) And IsButtonEnabled($win, 368) Then
			; Two looks in a row, so that a state that is only passing is not trusted
			If $allowedLastTime Then
				;Click - Setup new game
				If ClickButton($win, 368) Then DebugLog($g_logFile, "Pressed Setup new game (368), music says " & $status & ", event list says " & $state, @ScriptName, @ScriptLineNumber)
				Return
			EndIf
			$allowedLastTime = True
		Else
			$allowedLastTime = False
		EndIf
		Sleep(200)
	Until TimerDiff($timer) > 3000
	ErrorLog("Game loaded but not set up, press Setup new game by hand. Music says " & $status & ", event list before load '" & $before & "', now '" & $state & "', button 361 enabled " & IsButtonEnabled($win, 361) & ", 368 enabled " & IsButtonEnabled($win, 368), @ScriptName, @ScriptLineNumber)
EndFunc

Func MaySetUp($status, $before, $state)
	; Without a readable event list an armed game is set up again, as it always was
	If $status = "ARMED" And $before = "" And $state = "" Then Return True
	If $before <> "IDLE" And $before <> "ARMED" Then Return False
	Return ($status = "STANDBY" And $state = "IDLE") Or ($status = "ARMED" And $state = "ARMED")
EndFunc