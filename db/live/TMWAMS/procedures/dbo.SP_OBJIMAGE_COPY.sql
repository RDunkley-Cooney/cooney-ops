/*******************************************************************************************************************
Object Description:
This is a wrapper procedure to redirect the call to SP_OBJIMAGE_COPY to use the USP_OBJIMAGE_COPY


Revision History:
Date         Name             Label/PTS    Description
-----------  ---------------  ----------  ----------------------------------------
06/10/2016   Marc Bouchard    PTS 103072  Correct missing Primary image on Copy and only copy if > 0
08/16/2015   Mark Enlow       PTS 94317   Added check for duplicate before INSERT, Changed table variable name, Added line comments
10/22/2013   Marc Bouchard                Use Scope_IDENITY NOT @@IDENITY
01/29/2007   Marc Bouchard
10/24/2006   Marc Bouchard
10/23/2006   Marc Bouchard
********************************************************************************************************************/
CREATE PROCEDURE [dbo].[SP_OBJIMAGE_COPY]
(
@COPIEDOBJIMAGEID [INTEGER] OUTPUT
,@COPIEDOBJTYPE [SMALLINT] = NULL
,@COPIEDOBJID [INTEGER] = NULL
,@OBJTYPE [SMALLINT] = NULL
,@OBJID [INTEGER] = NULL
,@OBJIMAGEID [INTEGER] = NULL
)
AS
BEGIN
EXECUTE [dbo].[USP_OBJIMAGE_COPY] @COPIEDOBJIMAGEID OUTPUT, @COPIEDOBJTYPE,
@COPIEDOBJID, @OBJTYPE, @OBJID, @OBJIMAGEID;
END;
GO
