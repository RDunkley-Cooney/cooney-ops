----------------------------------
--- TMT AMS from TMWSYSTEMS
---
--- Changed 3/03/2016 MA Exclude returning rows with a section but without a non-comment line.  
--- Changed 9/23/2015 MA Resolved duplicate columns, removed space between two other column names..
--- Changed 9/01/2015 ME Deleted column os.INVOICENO because it was duplicate, modified CASE for [CREDIT ACCOUNT]
--- Changed 8/25/2015 RA Change to export the debit from the RO and Credit from the PO.
--- CREATED 8/10/2015 ME PTS - 92846 - External Get POs Order Detail for POs needing Approved

/* Procedure Call Example
DECLARE @ERRORID INT
DECLARE @ERRORDESCRIP VARCHAR(60)
EXECUTE TMWAMSEXT_PO_ORDER_DETAIL_GET @ERRORID, @ERRORDESCRIP, 630, 'LAWSON', 1033 
*/
CREATE PROCEDURE [dbo].[TMWAMSEXT_PO_ORDER_DETAIL_GET]
    (
      @ERRORID [INTEGER] OUTPUT ,
      @ERRORDESC [VARCHAR](255) OUTPUT ,
      @ORDERID [INTEGER] ,
      @INTEGRATION_NAME VARCHAR(12) = NULL ,
      @LCID INT

    )
AS
    BEGIN

        SET NOCOUNT ON;
        SET @ERRORID = 0;
        SET @ERRORDESC = 'No Error';

SELECT DISTINCT
                o.ORDERID ,
                o.ORDERTYPE ,
                o.ORDERNUM ,
                o.SHOPID AS ORDERSHOPID ,
                o.STATUS ,
                o.OPENED AS ORDEROPENED ,
                o.CLOSED ,
                o.PRIORITY ,
                o.VENDOR ,
             --   o.VENDACCT ,
                o.AMTPAID AS ORDERAMTPAID ,
                o.AMTUOM ,
                o.TAXOVERRIDE AS ORDERTAXOVERRIDE ,
                o.CREATEDON ,
                o.CREATEDBY ,
                o.CLOSEDBY ,
                o.CLOSEDON ,
                o.COMPLTDATE AS ORDERCOMPLTDATE,
                u.UNITNUMBER ,
                c.CUSTOMERNAME ,
                o.BILLTOID ,
                o.CUSTACCTID ,
                p.POTYPE ,
                p.TERMS ,
              --  p.PAYMETHOD ,
                p.SHIPVIA ,
                p.ACCCODE ,
                p.VENDACCT ,
                p.SHIPTOID ,
                p.SHIPNAME ,
                p.SHIPADDR1 ,
                p.SHIPADDR2 ,
                p.SHIPCITY ,
                p.SHIPSTATE ,
                p.SHIPZIP ,
                p.SHIPTRKNM ,
                p.ACCTTYPE AS ORDERACCTYPE ,
                os.SECTION ,
                os.SECTIONNUM ,
                os.SECSTATUS ,
                os.OPENED AS SECTIONOPENED ,
                os.COMPLTDATE AS SECTIONCOMPLTDATE ,
                [dbo].[TMT_PARSERTF](os.SECCOMMENT) AS [SECCOMMENT] ,
                os.TAXOVERRIDE AS SECTIONTAXOVERRIDE ,
                os.USERCODEID ,
                os.USERCODEVALUE ,
                ln.SECTION AS LINESECTION ,
                ln.LINEID ,
                ln.LINETYPE ,
                ln.LINESTATUS ,
                ln.SHOPID AS LINESHOPID ,
                ln.COMPCDKEY AS LINECOMPCDKEY ,
                ln.COMPCODE AS LINECOMPCODE ,
                ln.DESCRIP AS ORDERLNDESCRIP ,
                ln.VENDORLINE ,
                ln.HOURS ,
                ln.QTYREQD ,
                ln.QTYRCVD ,
                ln.QTYUOM ,
                ln.CHGAMT ,
                ln.CHGUOM ,
                ln.CHGCATEG ,
                ln.ADDITTYPE ,
                ln.TAXABLE ,
                ln.TAXAMT ,
                ln.CHGDATE ,
                ln.ACCTTYPE AS LINEACCTTYPE ,
                ln.VARIANCE ,
                ln.LINETOTAL ,
                ln.USERFLD1 ,
                ln.USERFLD2 ,
                ln.USERFLD3 ,
                ln.USERFLD4 ,
                ln.PARTNUMBER ,
                ln.MFGCODE ,
                poi.INVOICENO ,
                poi.INVDATE ,
                poi.AMTBILLED ,
                poi.AMTPAID AS INVOICEAMTPAID ,
                poi.CHECKNO ,
                poi.PAYDATE ,
                poi.DESCRIP AS POINVOICEDESCRIP ,
                poi.DISCPCT ,
                poi.DISCTAKEN ,
                poi.COMMENTS ,
                poi.PACKLISTNO ,
                poi.REMITVENDORID ,
                poi.PAYMETHOD ,
                vos.REPREASON ,
                vos.COMPCDKEY AS SECTIONCOMPCDKEY,
                vos.COMPCODE AS SECTIONCOMPCODE,
                vos.COMPLAINT ,
              --  vos.PRIORITY ,
                vos.DELREASON ,
                [dbo].[TMT_PARSERTF](vos.SECCOMMENT) AS [ROSECTIONCOMMENTS] ,
                
                CASE WHEN p.POTYPE = 'VENDOR RO'
                THEN
                     CASE WHEN ATDD.ACCOUNTSTRUCT IS NOT NULL
                     THEN ATDD.ACCOUNTSTRUCT
                     ELSE ATDD.ACCOUNTID
                END
               
                ELSE
                     CASE WHEN ATPODD.ACCOUNTSTRUCT IS NOT NULL
                     THEN ATPODD.ACCOUNTSTRUCT
                     ELSE ATPODD.ACCOUNTID
                END               
                END AS [DEBITACCOUNT] ,
                
                CASE WHEN ATDC.ACCOUNTSTRUCT IS NOT NULL
                     THEN ATDC.ACCOUNTSTRUCT
                     ELSE ATDC.ACCOUNTID
                END AS [CREDITACCOUNT]
                
        FROM    ORDERS o
                JOIN dbo.PURORDER p ON ( p.ORDERID = o.ORDERID )
                JOIN dbo.ORDERSEC os ON ( o.ORDERID = os.ORDERID )
                LEFT OUTER JOIN dbo.ORDERLN ln ON ( o.ORDERID = ln.ORDERID
                                                    AND os.SECTION = ln.SECTION
                                                    AND ln.LINETYPE <> 'COMMENT'
                                                  )
                LEFT OUTER JOIN dbo.POINVOIC poi ON ( o.ORDERID = poi.ORDERID
                                                      AND poi.INVOICENO = os.INVOICENO
                                                    )
                LEFT OUTER JOIN ORDERSEC vos ON ( vos.ORDERID = os.REFORDERID
                                                  AND vos.SECTION = os.REFSECTION
                                                  AND p.POTYPE = 'VENDOR RO'
                                                )
                LEFT OUTER JOIN dbo.ACCTTRAN atCredit ON ( atCredit.ORDERID = o.ORDERID
                                                           AND atCredit.SECTION = ln.SECTION
                                                           AND atCredit.LINEID = ln.LINEID
                                                         )
                LEFT OUTER JOIN dbo.ACCTTRAN atDebit ON ( atDebit.ORDERID = o.REFORDERID
                                                          AND atDebit.SECTION = ln.REFSECTION
                                                          AND atDebit.LINEID = ln.REFLINEID
                                                        )
                                                        
                               LEFT OUTER JOIN dbo.ACCTTRAN atpoDebit ON ( atpoDebit.ORDERID = o.ORDERID
                                                          AND atpoDebit.SECTION = ln.SECTION
                                                          AND atpoDebit.LINEID = ln.LINEID
                                                        )
               
               
                LEFT OUTER JOIN dbo.ATRANDET ATDD ON ( atDebit.TRANSID = ATDD.TRANSID
                                                       AND ATDD.TRNSACTTYPE = 'D'
                                                     )
                LEFT OUTER JOIN dbo.ATRANDET ATDC ON ( atCredit.TRANSID = ATDC.TRANSID
                                                       AND ATDC.TRNSACTTYPE = 'C'
                                                     )
                                                     
                                                                     LEFT OUTER JOIN dbo.ATRANDET ATPODD ON ( atpoDebit.TRANSID = ATPODD.TRANSID
                                                       AND ATPODD.TRNSACTTYPE = 'D'
                                                     )
                                                     
                LEFT OUTER JOIN dbo.UNITS u ON ( u.UNITID = o.UNITID )
                LEFT OUTER JOIN dbo.CUSTOMERS c ON ( c.CUSTID = o.CUSTID )
        WHERE   (o.ORDERID = @ORDERID) AND (ln.SECTION IS NOT NULL)
        ORDER BY os.SECTION ,
                ln.LINEID;

        IF @@ROWCOUNT = 0
            BEGIN
                SET @ERRORID = 539;
                SET @LCID = ISNULL(@LCID, 1033);
                SELECT  @ERRORDESC = [dbo].[TMT_STRING_TRANS_BY_LCID](@ERRORID,@LCID);
            END;
           
    END;
GO
