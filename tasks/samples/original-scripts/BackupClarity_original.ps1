#Backup Script
#Checks Clairity Backup files are created and recoreds details on CNYSQL1
#Created by Eric Rushlow on 04/22/2020

#Backup Location: B:\Clarity
#Backup Files *.CBK Full

#Create Backup Header SQL Records

$JobType = "Clarity"
$Description = "Clarity Backup"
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

#Move data from CNYAPP1 to CNYARC
$CurrentYear = get-date -Format ('yyyy')
$DPath = "\\Cnyarc\b$\Clarity\" + $CurrentYear
If (!(Test-Path -$DPath)) {
new-item -ItemType Directory -Path $DPath
}
C:
Get-ChildItem -Path C:\* -Include *.CBK | Move-Item -Destination $DPath

#Check Files created on CNYARC
C:
$files = Get-ChildItem -literalPath \\Cnyarc\b$\Clarity -Recurse -Include *.CBK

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
