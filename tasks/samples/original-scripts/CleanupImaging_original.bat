SET TaskNumber=1
SET ServerName="CnyIMG"
SET ServerIPAddress="192.168.64.4"
SET TaskStep="Start Task"
SET Description="Delete from I:\ImgTemp\"
SET "startTime=%time: =0%"

sqlcmd -S SQL1 -U TaskUser -P Password -d DBA -Q "exec InsertTaskDetailRecord $(TaskNumber), $(ServerName), $(ServerIPAddress), $(TaskStep), 0, $(Description)"

c:
cd\CleanupScripts

PushD "I:\ImgTemp\SynInvoicePrint\Processed" &&("forfiles.exe" /s /m "*.*" /d -30 /C "cmd /c del @path") &PopD
PushD "I:\ImgTemp\SynInvoicePrint" &&("forfiles.exe" /s /m "*.*" /d -30 /C "cmd /c del @path") &PopD
PushD "I:\TransfloMobile\Processed" &&("forfiles.exe" /s /m "*.*" /d -30 /C "cmd /c del @path") &PopD
PushD "C:\Program Files\Microdea\Synergize Process Server\Temp" &&("forfiles.exe" /s /m "*.*" /d -30 /C "cmd /c del @path") &PopD
PushD "C:\inetpub\logs\LogFiles\W3SVC1" &&("forfiles.exe" /s /m "*.*" /d -30 /C "cmd /c del @path") &PopD

SET TaskStep="End Task"
SET "endTime=%time: =0%"

for /F "tokens=1-4 delims=:.," %%a in ("%STARTTIME%") do (
	SET /A "start=(((%%a*60)+1%%b %% 100)*60+1%%c %% 100)*100+1%%d %% 100"
    )

for /F "tokens=1-4 delims=:.," %%a in ("%ENDTIME%") do (
	SET /A "end=(((%%a*60)+1%%b %% 100)*60+1%%c %% 100)*100+1%%d %% 100"
    )

SET /A elapsed=end-start

rem Format the results for output
SET /A hh=elapsed/(60*60*100), rest=elapsed%%(60*60*100), mm=rest/(60*100), rest%%=60*100, ss=rest/100, cc=rest%%100
    if %hh% lss 10 set hh=0%hh%
    if %mm% lss 10 set mm=0%mm%
    if %ss% lss 10 set ss=0%ss%
    if %cc% lss 10 set cc=0%cc%

SET Duration="%hh%:%mm%:%ss%.%cc%"

sqlcmd -S SQL1 -U TaskUser -P Password -d DBA -Q "exec InsertTaskDetailRecord $(TaskNumber), $(ServerName), $(ServerIPAddress), $(TaskStep), $(Duration), $(Description)"
