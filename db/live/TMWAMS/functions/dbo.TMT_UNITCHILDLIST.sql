CREATE FUNCTION [dbo].[TMT_UNITCHILDLIST] ( @UNITID [INTEGER] )
RETURNS @UNITCHILDLIST TABLE
		(
			UNITCHILDLISTID [INTEGER] IDENTITY ,
			UNITID [INTEGER] ,
			UNITTYPE [VARCHAR](12)
		)
AS 
		BEGIN
				DECLARE	@PARENT_UNITID [INTEGER]
				DECLARE	@UNITCHILD TABLE
						(
							[UNITCHILDID] [INTEGER] IDENTITY ,
							[UNITID] [INTEGER] ,
							[CHILDUNITID] [INTEGER]
						)

				INSERT	INTO @UNITCHILD
								( [UNITID] ,
									[CHILDUNITID]
								)
								SELECT	UT.[UNITID] ,
												UT.[CHILDUNITID]
								FROM		[dbo].[TMT_UNITCHILD](@UNITID) UT
								WHERE		UT.[UNTIL] IS NULL
								ORDER BY UT.[UNITID]

				IF ( SELECT	COUNT(1)
						 FROM		@UNITCHILD
					 ) = 1 
						BEGIN
								SELECT	@PARENT_UNITID = [UNITID]
								FROM		@UNITCHILD
								WHERE		[CHILDUNITID] = @UNITID

								INSERT	INTO @UNITCHILD
												( [UNITID] ,
													[CHILDUNITID] 
												)
												SELECT	UT.[UNITID] ,
																UT.[CHILDUNITID]
												FROM		[dbo].[TMT_UNITCHILD](@PARENT_UNITID) UT
												WHERE		UT.[UNTIL] IS NULL
																AND UT.[CHILDUNITID] <> @UNITID
												ORDER BY UT.[UNITID]	
						END

				INSERT	INTO @UNITCHILDLIST
								( [UNITID] ,
									[UNITTYPE]
								)
								SELECT DISTINCT
												V1.[UNITID] ,
												U.[TYPE] AS [UNITTYPE]
								FROM		( SELECT		[UNITID]
													FROM			@UNITCHILD
													UNION
													SELECT		[CHILDUNITID] AS UNITID
													FROM			@UNITCHILD
												) V1
												INNER JOIN [dbo].[UNITS] AS U ON V1.[UNITID] = U.[UNITID]
																												 AND u.[UNITID] <> @UNITID
				
				RETURN				
		END
GO
