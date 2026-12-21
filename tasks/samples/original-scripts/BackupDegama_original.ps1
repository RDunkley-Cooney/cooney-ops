$JobType = "Degama"
$Description = "Degama Backup"
$RunsOn = $env:computername
$ScheduleFrequency = "Daily at 8:00 AM"
$LastRun = Get-ScheduledTask $JobType | Get-ScheduledTaskInfo
$LastRun = get-date -Date $LastRun.LastRunTime -Format ('yyyy-MM-dd hh:mm:ss')


   $BackupHeader="

If NOT EXISTS (select JobType from BackupHeader where JobType = '$JobType')

INSERT INTO [dbo].[BackupHeader]
           ([JobType]
           ,[Description]
           ,[RunsOn]
           ,[ScheduleFrequency]
           ,[LastRun])
     VALUES
           ('$JobType'
           ,'$Description'
           ,'$RunsOn'
           ,'$ScheduleFrequency'
           ,'$LastRun')

Else Update BackupHeader
    SET
        LastRun = '$LastRun'
    WHERE
        JobType = '$JobType'
GO
"
Invoke-SQLcmd -ServerInstance "CNYSQL1" -query $BackupHeader -Username "app_ls" -Password "Password" -Database "DBA"

#Clean up files older then 7 days
C:
$Daysback = "-7"
$CurrentDate = Get-Date
$DatetoDelete = $CurrentDate.AddDays($Daysback)
Get-ChildItem -literalPath \\Cnyarc\b$\Degama\Daily | Where-Object { $_.LastWriteTime -lt $DatetoDelete } | Remove-Item

#Create Backups on CNYARC
$files = Get-ChildItem -Path C:\DTMS\Live\databases -Recurse -Include *.db
$DTS = "C:\PSC\OE102B\bin\_mprshut.exe"
$DTS_Action = "-C Backup online"
$Destination = "\\cnyarc\B$\Degama\Daily\"
$FileExtension = ".backup"
$TodayDate = get-date -Format ('MM-dd-yyyy')

foreach ($file in $files)
{
$Command = $DTS + " " + $file + " " + $DTS_Action + " " + $Destination + $TodayDate + "_" + $file.name +  $FileExtension
iex $Command
}

#Confirm File created and report details to SQL
C:
$files = Get-ChildItem -literalPath \\Cnyarc\b$\Degama\Daily -Recurse -Include *.backup

foreach ($file in $files)
{
      $fileName = $file.Name
   $FileDate = get-date -Date $file.CreationTime -Format ('yyyy-MM-dd')
   $FileSize = $file.Length

   If($FileSize -gt 1TB){
   $FileUnit = "TB"
   $FileSize = $FileSize / 1TB}
   ElseIF($FileSize -gt 1GB){
   $FileUnit = "GB"
   $FileSize = $FileSize / 1GB}
   ElseIF($FileSize -gt 1MB){
   $FileUnit = "MB"
   $FileSize = $FileSize / 1MB}
   ElseIF($FileSize -gt 1KB){
   $FileUnit = "KB"
   $FileSize = $FileSize / 1KB}

   $FileSize = [math]::round($FileSize,2)
   $FileType = $file.name.substring($file.name.lastindexof('.') + 1)
   $JobType = "Degama"
   $JobRunDateTime = get-date -Format ('yyyy-MM-dd hh:mm:ss')
   $FileOnDisk = "Active"

   $BackupDetails="

If NOT EXISTS (select filename from BackupDetails where filename = '$FileName')

INSERT INTO [dbo].[BackupDetails]
           ([FileDate]
           ,[FileName]
           ,[FileSize]
           ,[FileUnit]
           ,[FileType]
           ,[JobType]
           ,[JobRunDateTime]
           ,[FileOnDisk])
     VALUES
           ('$FileDate'
           ,'$FileName'
           ,'$FileSize'
           ,'$FileUnit'
           ,'$FileType'
           ,'$JobType'
           ,'$JobRunDateTime'
           ,'$FileOnDisk')
Else

INSERT INTO [dbo].[BackupDetails]
        ([FileOnDisk])
VALUES
        ('NULL')
GO
"

Invoke-SQLcmd -ServerInstance "CNYSQL1" -query $BackupDetails -Username "app_ls" -Password "Password" -Database "DBA"

}
