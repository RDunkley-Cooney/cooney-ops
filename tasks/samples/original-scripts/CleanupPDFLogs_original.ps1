#Script cleans up PDF and log files


$AdHockJobDir = "C:\temp\adhocjob"
$EmailDir = "C:\temp\email"
$FileShare = "\\cnydc\company\DegamaStatements"
$DTMS = "C:\DTMS"
$DaysAgo = (Get-Date).AddDays(-32)

#Clean up PDF's from AdHocJob which sends out monthly account staments
remove-item -path $AdHockJobDir -include *.pdf
Get-ChildItem -Path $AdHockJobDir | Where-Object { !$_.PSIsContainer -and $_.CreationTime -lt $DaysAgo } | Remove-Item -Include *.log
#Clean up Old PDF on comany share
Get-ChildItem -Path $FileShare | Where-Object { !$_.PSIsContainer -and $_.CreationTime -lt $DaysAgo } | Remove-Item -Include *.pdf
#clean up Email Logs
Get-ChildItem -Path $EmailDir | Where-Object { !$_.PSIsContainer -and $_.CreationTime -lt $DaysAgo } | Remove-Item -Include *.log
#Clean up PDF's from DTMS folder
get-childitem -Path $DTMS | where {$_.name -like "*.pdf"} | remove-item
