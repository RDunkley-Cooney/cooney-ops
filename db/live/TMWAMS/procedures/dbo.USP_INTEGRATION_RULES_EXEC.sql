CREATE PROCEDURE [dbo].[USP_INTEGRATION_RULES_EXEC]
AS
BEGIN
DECLARE @IntMessageId int,
@MessageXml xml,
@IntErrorId int,
@ErrorMessage nvarchar(max),-- Message in Integration_Error Table
@TriggerType nvarchar(max),
@ActionType nvarchar(max),
@TriFieldPath nvarchar(max),
@TriFieldValue nvarchar(max),
@ActFieldPath nvarchar(max),
@ActFieldValue nvarchar(max),
@IntegrationRulesId int,
@IntegrationErrorId int,
--Declare @ErrorMessage nvarchar(max)
@sql nvarchar(max),
@sqlExist nvarchar(max),
@sqlUpdate nvarchar(max),
@sqlInsert nvarchar(max),
@sqlDelete nvarchar(max),
@NodeExists int,
@TriFieldOldValue nvarchar(200),
@IsNumber int,
@TrigAttributeValue nvarchar(max)
-----------------------------------------
--Parsing each row in Integration_Message
BEGIN TRY
DECLARE INTMSG_CURSOR CURSOR FOR
SELECT
IntMessageID,
MessageXML
FROM Integration_Message
OPEN INTMSG_CURSOR
FETCH NEXT FROM INTMSG_CURSOR
INTO @IntMessageId, @MessageXml
WHILE @@Fetch_STATUS = 0
BEGIN
PRINT 'INTMESSAGEID:' + CAST(@IntMessageId AS varchar(10))
--Parse each row in Integration_Rules table for each message
DECLARE INTRUL_CURSOR CURSOR FOR
SELECT
Integration_RulesId
FROM Integration_Rules
OPEN INTRUL_CURSOR
FETCH NEXT FROM INTRUL_CURSOR
INTO @IntegrationRulesId
WHILE @@FETCH_STATUS = 0
BEGIN
--Dowork
IF EXISTS (SELECT
Trigger_Type,
Field_Path,
Field_Value,
Integration_RulesId
FROM Integration_Trigger
WHERE Integration_RulesId = @IntegrationRulesId)
BEGIN
--Open cursor for Trigger and check if there is an action for the same rule
PRINT 'Has Trigger'
DECLARE INTTRIG_CURSOR CURSOR FOR
SELECT
Trigger_Type,
Field_Path,
Field_Value,
Integration_RulesId
FROM Integration_Trigger
WHERE Integration_RulesId = @IntegrationRulesId
OPEN INTTRIG_CURSOR
FETCH NEXT FROM INTTRIG_CURSOR
INTO @TriggerType, @TriFieldPath, @TriFieldValue, @IntegrationRulesId
WHILE @@FETCH_STATUS = 0
BEGIN
--Print 'Has Trigger'
IF EXISTS (SELECT
Action_Type,
Field_Path,
Field_Value,
Integration_RulesId
FROM Integration_Action
WHERE Integration_RulesId = @IntegrationRulesId)
BEGIN
PRINT 'Trigger: Has Action for RuleID' + CAST(@IntegrationRulesId AS varchar(10))
DECLARE INTACT_CURSOR CURSOR FOR
SELECT
Action_Type,
Field_Path,
Field_Value,
Integration_RulesId
FROM Integration_Action
WHERE Integration_RulesId = @IntegrationRulesId
OPEN INTACT_CURSOR
FETCH NEXT FROM INTACT_CURSOR
INTO @ActionType, @ActFieldPath, @ActFieldValue, @IntegrationRulesId
WHILE @@FETCH_STATUS = 0
BEGIN
PRINT 'Has action For Trigger'
IF (CHARINDEX('Field Value Equals', @TriggerType) > 0)
BEGIN
PRINT 'Equals'
--Check if node exists in xml or not
--set @MessageXml = convert(xml, (select MessageXML from Integration_Message where
--intmessageid=@IntMessageId))
SET @TriFieldOldValue = (SELECT
REVERSE(SUBSTRING(REVERSE(@TriFieldPath), 0, LEN(LEFT(REVERSE(@TriFieldPath), CHARINDEX('/', REVERSE(@TriFieldPath)))))))
PRINT 'TriFieldOldValue' + @TriFieldOldValue
--Set @TriFieldPath = (Select Substring(@TriFieldPath, 0 , (Len(@TriFieldPath)-Len(@TriFieldOldValue))))
IF PATINDEX('%[0-9]%',@TriFieldOldValue) > 0
Begin
SET @IsNumber = 1
END
ELSE
BEGIN
SET @IsNumber = 0
END
IF (@IsNumber = 0)
BEGIN
PRINT 'Inside Is not number'
IF OBJECT_ID('tempdb..#temp') IS NOT NULL
DROP TABLE #temp
CREATE TABLE #temp (
NodeExists int
)
SET @sql = N'Select @MessageXml.exist(''' + @TriFieldPath + ''')';
INSERT INTO #temp (NodeExists)
EXEC sp_executesql @sql,
N'@MessageXml Xml',
@MessageXml
SELECT
@NodeExists = COUNT(*)
FROM #temp
IF (@NodeExists = 1)
BEGIN
PRINT 'Node Exists'
IF CHARINDEX('Delete', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Delete equals'
IF CHARINDEX('Delete', @ActionType) > 0
BEGIN
PRINT 'Act Update Delete'
IF CHARINDEX('/', @ActionType) > 0
BEGIN
SET @sql = N'update Integration_Message
Set MessageXml.modify(''delete ' + @ActFieldPath + ''') where IntMessageId = ' + CAST(@IntMessageId AS nvarchar(10)) + ''
EXEC sp_executesql @sql
END
END
END
ELSE
IF CHARINDEX('Update', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Update equals'
IF CHARINDEX('Update', @ActionType) > 0
BEGIN
PRINT 'Act Update equals'
--Update the node value in XML
SET @sql = N'update Integration_Message
Set
MessageXml.modify(''replace value of(' + @ActFieldPath + '/text())[1] with "' + @ActFieldValue + '"'')
where intmessageId=' + CAST(@IntMessageId AS nvarchar(10)) + ''
EXEC sp_executesql @sql
END
END
ELSE
IF CHARINDEX('Insert', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Value Insert'
IF CHARINDEX('Insert', @ActionType) > 0
BEGIN
PRINT 'Action type Insert'
SET @sql = N'update Integration_Message
Set
MessageXml.modify(''insert  ' + @ActFieldValue + ' into  (/' + @ActFieldPath + ')'')
where intmessageId= ' + CAST(@IntMessageId AS nvarchar(10)) + ''
EXEC sp_executesql @sql
END
END
END
ELSE
BEGIN
PRINT 'Node does Not Exists'
END
IF OBJECT_ID('tempdb..#temp') IS NOT NULL
DROP TABLE #temp
END
ELSE
BEGIN
PRINT 'Trigger Field Path Is Numeric'
SET @TriFieldOldValue = (SELECT
REVERSE(SUBSTRING(REVERSE(@TriFieldPath), 0, LEN(LEFT(REVERSE(@TriFieldPath), CHARINDEX('/', REVERSE(@TriFieldPath)))))))
SET @TriFieldPath = (SELECT
SUBSTRING(@TriFieldPath, 0, (LEN(@TriFieldPath) - LEN(@TriFieldOldValue))))
IF CHARINDEX('Update', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Update equals'
IF CHARINDEX('Update', @ActionType) > 0
Begin
SET @sql = N'update Integration_Message
Set
MessageXml.modify(''replace value of (' + @ActFieldPath + '/text())[1]
with
(
if(( ' + @TriFieldPath + ')[1] = "' + @TriFieldOldValue + '") then
"' + @ActFieldValue + '"
else
" "
)
'')
Where intmessageid=' + CAST(@IntMessageId AS nvarchar(10)) + ''
PRINT @sql
EXEC sp_executesql @sql
End
END
IF CHARINDEX('Delete', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Delete equals'
IF CHARINDEX('Delete', @ActionType) > 0
Begin
DECLARE INTERR_CURSOR CURSOR FOR
SELECT
Integration_ErrorId,
[Message]
FROM Integration_Error
WHERE IntMessageId = @IntMessageId
OPEN INTERR_CURSOR
FETCH NEXT FROM INTERR_CURSOR
INTO @IntegrationErrorId, @ErrorMessage
WHILE @@Fetch_STATUS = 0
BEGIN
PRINT 'inside error'
Print 'Delete the error message and Integration Message '
set @sql = N'select @TrigAttributeValue = Cast(MessageXML.query('''+@TriFieldPath+'/text()'') as nvarchar(max)) from Integration_Message where intmessageid= '+CAST(@IntMessageId AS nvarchar(10))+''
Exec sp_executesql @sql, N'@TrigAttributeValue nvarchar(max) OUTPUT', @TrigAttributeValue OUTPUT
select @TrigAttributeValue
Print 'Attribtute Value' +@TrigAttributeValue
Print 'Old Value' + @TriFieldOldValue
IF(@TrigAttributeValue = @TriFieldOldValue)
Begin
Print 'Delete INtegration Message and INtegration Error'
INSERT INTO [TFW].[dbo].[INTEGRATION_ERROR_ARCHIVE]
([INTEGRATION_ERRORID],[INTMESSAGEID],[ERRORID],[MESSAGE],[SEVERITY]
,[ERROR_DATE],[COLUMN_NUMBER],[STARTPOS],[ENDPOS],[XPATH],[MODIFIED]
,[MODIFIEDBY],[ERROREDITED])
Select [INTEGRATION_ERRORID],[INTMESSAGEID],[ERRORID],[MESSAGE],[SEVERITY]
,[ERROR_DATE],[COLUMN_NUMBER],[STARTPOS],[ENDPOS],[XPATH],[MODIFIED]
,[MODIFIEDBY],[ERROREDITED]
FROM INtegration_ERROR where INTEGRATION_ERRORID=@IntegrationErrorId
--Deleting the error from INTEGRATION_ERROR table
DELETE Integration_Error
WHERE Integration_Errorid = @IntegrationErrorId
IF EXISTS (SELECT
Integration_ErrorId,
[Message]
FROM Integration_Error
WHERE IntMessageId = @IntMessageId)
BEGIN
PRINT 'Do nothing because the Integration Message has other errors to be deleted.'
END
ELSE
BEGIN
PRINT 'Message has no more errors. So deleting the Integraion Message id'
INSERT INTO [TFW].[dbo].[INTEGRATION_MESSAGE_ARCHIVE]
([INTMESSAGEID],[INTEGRATIONID] ,[MESSAGESTATUS],[MESSAGESTR],[USERSID],[EMPDRVID],[UNITID],[ORDERID],[CALLID]
,[INSPRPTID],[SHOPID],[MESSAGEDATE],[PROCESSED],[MODIFIEDBY],[MODIFIED],[CUSTID],[FIELDNAME1],[FIELDVALUE1]          ,[FIELDNAME2],[FIELDVALUE2],[BATCHID],[MESSAGETYPE],[MESSAGEEDITOR],[MESSAGEXML])
select [INTMESSAGEID],[INTEGRATIONID],[MESSAGESTATUS],[MESSAGESTR],[USERSID],[EMPDRVID],[UNITID],[ORDERID],[CALLID],[INSPRPTID],[SHOPID],[MESSAGEDATE],[PROCESSED],[MODIFIEDBY],[MODIFIED],[CUSTID],[FIELDNAME1],[FIELDVALUE1],[FIELDNAME2],[FIELDVALUE2],[BATCHID],[MESSAGETYPE],[MESSAGEEDITOR],[MESSAGEXML]
from INtegration_Message where intmessageid=@IntMessageId
DELETE Integration_Message
WHERE IntMessageId = @IntMessageId
END
End
FETCH NEXT FROM INTERR_CURSOR
INTO @IntegrationErrorId, @ErrorMessage
END --End INTERR_CURSOR
CLOSE INTERR_CURSOR;
DEALLOCATE INTERR_CURSOR;
END
END
END  --Else not numeric end
END --End Field Value Equals
IF (CHARINDEX('Field Value Contains', @TriggerType) > 0)
BEGIN
PRINT 'Contains'
IF CHARINDEX('Delete', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Delete Contains'
END
ELSE
IF CHARINDEX('Update', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Update Contains'
IF CHARINDEX('Update', @ActionType) > 0
BEGIN
PRINT 'Act Update contains'
--Update the node value in XML
DECLARE @XMLDataString varchar(max)
SET @XMLDataString = CAST(@MessageXml AS varchar(max))
IF CHARINDEX('/', @TriFieldPath) > 0
BEGIN
PRINT 'TriFieldPath contains xpath'
-- to repalce a node if fieldpath contains xpath for fieldvalue contains
END
ELSE
BEGIN
IF CHARINDEX(@TriFieldPath, @XMLDataString) > 0
BEGIN
PRINT 'TriFieldPath does not contain xpath'
IF CHARINDEX(@ActFieldValue, @XMLDataString) > 0
PRINT 'String already present in XML'
ELSE
BEGIN
UPDATE Integration_Message
SET MessageXml = CAST((REPLACE(@XMLDataString, @ActFieldPath, @ActFieldValue)) AS xml)
WHERE IntMessageId = @IntMessageId
END
END
ELSE
BEGIN
PRINT 'Field value doesnt contain:' + @TriFieldPath;
END
END
END
END
END
IF CHARINDEX('Error Message Equals', @TriggerType) > 0
BEGIN
DECLARE INTERR_CURSOR CURSOR FOR
SELECT
Integration_ErrorId,
[Message]
FROM Integration_Error
WHERE IntMessageId = @IntMessageId
OPEN INTERR_CURSOR
FETCH NEXT FROM INTERR_CURSOR
INTO @IntegrationErrorId, @ErrorMessage
WHILE @@Fetch_STATUS = 0
BEGIN
PRINT 'inside error'
PRINT 'Trig Type Error equals'
IF CHARINDEX('Delete', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Delete Equlas'
IF CHARINDEX('Delete', @ActionType) > 0
BEGIN
PRINT 'Action Delete Error Equals'
IF @TriFieldPath = @ErrorMessage
BEGIN
--Insert into [INTEGRATION_MESSAGE_ARCHIVE]
INSERT INTO [TFW].[dbo].[INTEGRATION_ERROR_ARCHIVE]
([INTEGRATION_ERRORID],[INTMESSAGEID],[ERRORID],[MESSAGE],[SEVERITY]
,[ERROR_DATE],[COLUMN_NUMBER],[STARTPOS],[ENDPOS],[XPATH],[MODIFIED]
,[MODIFIEDBY],[ERROREDITED])
Select [INTEGRATION_ERRORID],[INTMESSAGEID],[ERRORID],[MESSAGE],[SEVERITY]
,[ERROR_DATE],[COLUMN_NUMBER],[STARTPOS],[ENDPOS],[XPATH],[MODIFIED]
,[MODIFIEDBY],[ERROREDITED]
FROM INtegration_ERROR where INTEGRATION_ERRORID=@IntegrationErrorId
--Deleting the error from INTEGRATION_ERROR table
DELETE Integration_Error
WHERE Integration_Errorid = @IntegrationErrorId
IF EXISTS (SELECT
Integration_ErrorId,
[Message]
FROM Integration_Error
WHERE IntMessageId = @IntMessageId)
BEGIN
PRINT 'Do nothing because the Integration Message has other errors to be deleted.'
END
ELSE
BEGIN
PRINT 'Message has no more errors. So deleting the Integraion Message id'
INSERT INTO [TFW].[dbo].[INTEGRATION_MESSAGE_ARCHIVE]
([INTMESSAGEID],[INTEGRATIONID] ,[MESSAGESTATUS],[MESSAGESTR],[USERSID],[EMPDRVID],[UNITID],[ORDERID],[CALLID]
,[INSPRPTID],[SHOPID],[MESSAGEDATE],[PROCESSED],[MODIFIEDBY],[MODIFIED],[CUSTID],[FIELDNAME1],[FIELDVALUE1]          ,[FIELDNAME2],[FIELDVALUE2],[BATCHID],[MESSAGETYPE],[MESSAGEEDITOR],[MESSAGEXML])
select [INTMESSAGEID],[INTEGRATIONID],[MESSAGESTATUS],[MESSAGESTR],[USERSID],[EMPDRVID],[UNITID],[ORDERID]           ,[CALLID],[INSPRPTID],[SHOPID],[MESSAGEDATE],[PROCESSED],[MODIFIEDBY],[MODIFIED],[CUSTID],[FIELDNAME1],[FIELDVALUE1]         ,[FIELDNAME2],[FIELDVALUE2],[BATCHID],[MESSAGETYPE],[MESSAGEEDITOR],[MESSAGEXML]
from INtegration_Message where intmessageid=@IntMessageId
DELETE Integration_Message
WHERE IntMessageId = @IntMessageId
END
END
END
END
ELSE
IF CHARINDEX('Update', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Update Equals'
IF CHARINDEX('Update', @ActionType) > 0
BEGIN
PRINT 'Action Update Error Equals'
PRINT 'Error Message' + @ErrorMessage
PRINT 'Error Message' + @TriFieldPath
IF @TriFieldPath = @ErrorMessage
BEGIN
PRINT 'inside test'
SET @sql = N'update Integration_Message
Set
MessageXml.modify(''replace value of (' + @ActFieldPath + '/text())[1] with " ' + @ActFieldValue + '"'')
where intmessageId= ' + CAST(@IntMessageId AS nvarchar(10)) + ''
EXEC sp_executesql @sql
END
END
END
ELSE
IF CHARINDEX('Insert', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Value Insert'
IF CHARINDEX('Insert', @ActionType) > 0
BEGIN
PRINT 'Action type Insert'
IF @TriFieldPath = @ErrorMessage
BEGIN
SET @sql = N'update Integration_Message
Set
MessageXml.modify(''insert  ' + @ActFieldValue + ' into  (/' + @ActFieldPath + ')'')
where intmessageId= 16'
EXEC sp_executesql @sql
END
END
END
FETCH NEXT FROM INTERR_CURSOR
INTO @IntegrationErrorId, @ErrorMessage
END --End INTERR_CURSOR
CLOSE INTERR_CURSOR;
DEALLOCATE INTERR_CURSOR;
END
IF CHARINDEX('Error Message Contains', @TriggerType) > 0
BEGIN
DECLARE INTERR_CURSOR CURSOR FOR
SELECT
Integration_ErrorId,
[Message]
FROM Integration_Error
WHERE IntMessageId = @IntMessageId
OPEN INTERR_CURSOR
FETCH NEXT FROM INTERR_CURSOR
INTO @IntegrationErrorId, @ErrorMessage
WHILE @@Fetch_STATUS = 0
BEGIN
PRINT 'Error Message Contains'
PRINT 'Trig Type Error contains'
IF CHARINDEX('Delete', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Delete contains'
END
ELSE
IF CHARINDEX('Update', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Update Contains'
IF CHARINDEX('Update', @ActionType) > 0
BEGIN
PRINT 'Action Update Error Contains'
PRINT 'Error Message' + @ErrorMessage
PRINT 'Error Message' + @TriFieldPath
IF CHARINDEX(@TriFieldPath, @ErrorMessage) > 0
BEGIN
PRINT 'inside test contains'
SET @sql = N'update Integration_Message
Set
MessageXml.modify(''replace value of (' + @ActFieldPath + '/text())[1] with " ' + @ActFieldValue + '"'')
where intmessageId= ' + CAST(@IntMessageId AS nvarchar(10)) + ''
EXEC sp_executesql @sql
END
END
END
ELSE
IF CHARINDEX('Insert', @TriFieldValue) > 0
BEGIN
PRINT 'Trig Value Insert'
IF CHARINDEX('Insert', @ActionType) > 0
BEGIN
PRINT 'Action type Insert'
IF CHARINDEX(@TriFieldPath, @ErrorMessage) > 0
BEGIN
SET @sql = N'update Integration_Message
Set
MessageXml.modify(''insert  ' + @ActFieldValue + ' into  (/' + @ActFieldPath + ')'')
where intmessageId= 16'
EXEC sp_executesql @sql
END
END
END
FETCH NEXT FROM INTERR_CURSOR
INTO @IntegrationErrorId, @ErrorMessage
END --End INTERR_CURSOR
CLOSE INTERR_CURSOR;
DEALLOCATE INTERR_CURSOR;
END
FETCH NEXT FROM INTACT_CURSOR
INTO @ActionType, @ActFieldPath, @ActFieldValue, @IntegrationRulesId
END --End INTTRIG_CURSOR
CLOSE INTACT_CURSOR;
DEALLOCATE INTACT_CURSOR;
END
ELSE
BEGIN
PRINT 'Inside Trigger: No action present'
IF (CHARINDEX('Field Value Equals', @TriggerType) > 0)
BEGIN
PRINT 'Equals'
END
END
FETCH NEXT FROM INTTRIG_CURSOR
INTO @TriggerType, @TriFieldPath, @TriFieldValue, @IntegrationRulesId
END --End INTTRIG_CURSOR
CLOSE INTTRIG_CURSOR;
DEALLOCATE INTTRIG_CURSOR;
END

ELSE ---Checking if action is present without a trigger
BEGIN
IF EXISTS (SELECT
Action_Type,
Field_Path,
Field_Value,
Integration_RulesId
FROM Integration_Action
WHERE Integration_RulesId = @IntegrationRulesId)
BEGIN
PRINT 'if action is present:' + CAST(@IntegrationRulesId AS varchar(10));
--Check if there is an action associated with the same rule
DECLARE INTACT_CURSOR CURSOR FOR
SELECT
Action_Type,
Field_Path,
Field_Value,
Integration_RulesId
FROM Integration_Action
WHERE Integration_RulesId = @IntegrationRulesId
OPEN INTACT_CURSOR
FETCH NEXT FROM INTACT_CURSOR
INTO @ActionType, @ActFieldPath, @ActFieldValue, @IntegrationRulesId
WHILE @@FETCH_STATUS = 0
BEGIN
PRINT 'Inside Action without trigger'
IF CHARINDEX('Update', @ActionType) > 0
BEGIN
PRINT 'inside only action update'
SET @sql = N'update Integration_Message
Set
MessageXml.modify(''replace value of (' + @ActFieldPath + '/text())[1] with " ' + @ActFieldValue + '"'')
where intmessageId= ' + CAST(@IntMessageId AS nvarchar(10)) + ''
EXEC sp_executesql @sql
END
IF CHARINDEX('Delete', @ActionType) > 0
BEGIN
IF CHARINDEX('/', @ActFieldPath) > 0
BEGIN
PRINT 'inside only action Delete with Xpath'
SET @sql = N'update Integration_Message
Set MessageXml.modify(''delete ' + @ActFieldPath + ''') where IntMessageId = ' + CAST(@IntMessageId AS nvarchar(10)) + ''
EXEC sp_executesql @sql
END
ELSE
BEGIN
PRINT 'Inside only action delete without Xpath. So will delete the whole integration Message'
END
END
FETCH NEXT FROM INTACT_CURSOR
INTO @ActionType, @ActFieldPath, @ActFieldValue, @IntegrationRulesId
END --End INTTRIG_CURSOR
CLOSE INTACT_CURSOR;
DEALLOCATE INTACT_CURSOR;
END
ELSE
BEGIN
PRINT 'Do nothing since there is neither a Trigger nor an Action for this rule'
--Do nothing since there is neither a Trigger nor an Action for this rule
END
END -- End if exists Trigger table
FETCH NEXT FROM INTRUL_CURSOR
INTO @IntegrationRulesId
END --INTRUL_CURSOR
CLOSE INTRUL_CURSOR;
DEALLOCATE INTRUL_CURSOR;

FETCH NEXT FROM INTMSG_CURSOR
INTO @IntMessageId, @MessageXml
END --INTMSG_CURSOR
CLOSE INTMSG_CURSOR;
DEALLOCATE INTMSG_CURSOR;
END TRY
BEGIN CATCH
PRINT 'Error executing the stored procedure. In Catch Statement'
END CATCH
END
GO
