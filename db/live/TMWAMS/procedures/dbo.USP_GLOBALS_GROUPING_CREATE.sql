----------------------------------
--- TMT AMS from TMWSYSTEMS
--- VERSION 12.20 SQL SCRIPT
--- TMT1210_Script4.sql
---
---  CREATED 11/15/2011 MB (PCR: 7677)
---	 CHANGED 02/24/2011 SK handled parent maptype is different (e.g., user ops dependent on company ops)
---	 CHANGED 09/20/2010 SK issue with GROUPNAME being NULL
---  CHANGED 09/16/2010 MB issue with IF exists on insert
---  CHANGED 08/26/2010  SK (PCR 7013,7046)
---		-added optional parameters MAPTYPE & MAPPING
---		 to support inserting default user options
---		-added optional parameter MUTUALLYEXCLUSIVE
---		 to support mutually exclusive global options
---		 (e.g., can only check one member of a checkbox group)
---  CREATED 07/14/2010 MB (PCR 7013)
----------------------------------
CREATE PROCEDURE [dbo].[USP_GLOBALS_GROUPING_CREATE]
(
@MAPTYPE           [CHAR](1) = 'C',
@GLBSECTION        [VARCHAR](12),
@GLBKEY            [VARCHAR](12),
@MAPPING           [VARCHAR](12) = 'TMT',
@PARENTMAPTYPE     [CHAR](1) = 'C',
@PARENTGLBSECTION  [VARCHAR](12) = NULL,
@PARENTKEY         [VARCHAR](12) = NULL,
@GROUPNAME         [VARCHAR](50) = '',
@MUTUALLYEXCLUSIVE [CHAR](1) = 'N'
)
AS
BEGIN
DECLARE @PARENTGLOBALSID INTEGER
DECLARE @DEPENDENTGLOBALSID INTEGER
DECLARE @GLOBALSID INTEGER


EXECUTE dbo.[USP_GLOBALS_OPTIONS_GROUPING_CREATE] @MAPTYPE, @GLBSECTION,
@GLBKEY, @PARENTMAPTYPE, @PARENTGLBSECTION, @PARENTKEY, @GROUPNAME,
@MUTUALLYEXCLUSIVE

END
GO
