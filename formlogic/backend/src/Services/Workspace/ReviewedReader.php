<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use FormLogic\Services\NativeAppService;
use PDO;

/**
 * Shared checks for isolated, read-only specialist proposals. Only trusted
 * host code may construct the context. Never accept it from either guest.
 */
abstract class ReviewedReader
{
    /** Exact backend bytes used for these local installations. */
    private const BACKENDS=[
        'FL-001'=>'c268d51878738c055c5424ce2dbf63178350022313fad25644ba95839123943d',
        'FL-002'=>'186cb9169585480ae1f7d9c7ec5f21bb9d216d05ccd8928e6f7ccb3f08242f82',
        'FL-003'=>'698c37b76062e7d11a80022717fb44b20c6f96c90150ce271e871900a9b8c473',
        'FL-004'=>'31be24fcbed07a509e0ae343b97f381a0061b1fc7cf87168def3f586e898c4a5',
        'FL-005'=>'2cc55ba291b6a61a213cd14534b3bf86eed1b062d0b6bd44e1a89b713536b22c',
        'FL-006'=>'5e87f1868e070269921471a858bbe134551c22608661a8436fb6bbf55d1902f1',
        'FL-007'=>'d57208deeb9024471131ae07bc5a4f11773fb3ee70ae3fb894b18f76274e76a5',
        'FL-008'=>'708095915b2cbce24386d6c088e044f4e4d64d80a19320ef257a2547ff6bab7e',
        'FL-009'=>'c4b568f75eba0e36de88110564d91075577a21bf8c91746c7979a08e072767dc',
        'FL-010'=>'b5d681c099fce77583c7cf46cd67ae8c944e6fc088927d4efe82d8ca214f9889',
        'FL-011'=>'e183dcfd6613e6983b4c65138b1f73ed2840f6fde5855b9fd6551156fdbb702a',
        'FL-012'=>'da5b2dfc6c839130c4ee77e93a25222c9cd4a0bf2425a21857b26c9143c1124e',
        'FL-013'=>'0d8197e1c91ea602a50c42f21da8db71fa7b00c216e3c476f5fc43b355c16217',
        'FL-014'=>'991e3ec568e448da7f907627b7e172132d04dcc9d303e1a0fb4295ae4482e675',
        'FL-015'=>'11ab09078b75ad8514de0cb1f0ec0077423a99a03a8545007f1002257f3bd5a5',
        'FL-016'=>'c0e84ebf3f40efed84c818e0a58c9b2c2514b6a1e680196eec03ccc918da9568',
        'FL-017'=>'2685e224600af2e23d857a76c96442b9efcb6354cd45ddc63d352b89551f573c',
        'FL-018'=>'40d3a2351c1b73e1dc09ab3033b076fe4bba590bb3428aa48494ac5aa859a4a4',
        'FL-019'=>'44465029569797a63226f20289294dfcf4bf2db5e0b26e51f8776c85b29a85d3',
        'FL-020'=>'b6ae5bc9fee7cd84f5759ed3037f3072b92928596cef8e63da532d9c1c3570ac',
        'FL-021'=>'4569bc086553cedb76e43fa5802b41f222bfb15009fcc6d4a9d275cbad050238',
        'FL-022'=>'5276c7ed6a8d762433e50a57798429c1b579d7ff4f5827edffd12e04ee5154b9',
        'FL-023'=>'3858b5ebc6d1dc1c50bc47234b1ee8fe48cb41460ecf5453b97f1cb68e0e7e9f',
        'FL-024'=>'02306fa809ba1c1349b15dcd6c376cc1978e1e0c85029f88c7d3c083c146c2f5',
        'FL-025'=>'6b8387c912de70ff39962954915b57b978b508491ebaf5ad9da178ccb9898fc0',
        'FL-026'=>'fcee33d3a121c3a392001593d2df23029455a4e9bb52e8d7e15c0c7b4b085113',
        'FL-027'=>'77b09b35276a027a5b431a897bacb588ab54076d1c300c5801a7198ccff3ab03',
        'FL-028'=>'cfb4f0b46f3ce4b828f15bc4cc1cb8f7c435d5680ecf849486c2954e12d721ba',
        'FL-029'=>'976f090d43b215afb9d11a63d830667fd477eabe0acd0a0221c7453fe0a95f14',
        'FL-030'=>'f0e9b9984e76eff762ca12f1c8cf081e030da28417ef74a422ba61d7441c439a',
        'FL-031'=>'b9756239588b44fef73df348ba43e445a10c8addd5218bb16c0bfe5f9757be3f',
        'FL-032'=>'3d42aa7f57498eabd6979bced303f30976110968477a65514f84b43fc3f70b9d',
        'FL-033'=>'6b6925e64cd80bb3ad2459002a0d4e5a7f862aa411e9d2aea48639653acf6b1a',
        'FL-034'=>'fa71fb1821f4f86f564558cfe7b3098596ac9ab366035a67a2d114e825f1731c',
        'FL-035'=>'cb0acc00a64fffb03d029dd111b8837433b140a0961833e315883d352a6e0186',
        'FL-036'=>'37c5875fb773cd51cb18daaa0caa93417870acafed82455d4bd7a53482f9f34a',
        'FL-037'=>'e9307ceb3fc35181f979493a357df83df8fff7e71dd77f6352d656847c757d44',
        'FL-038'=>'234b3461b82b17352a6578c16f064fd0fc4f7258044aaba4c38b4841e0c74dfd',
        'FL-039'=>'c5442a537fbe43bc1e832b299fb28314580d11fda1969a42f778062879c12465',
        'FL-040'=>'99a088c86e71e49b9703e03601c24f7e80f4efaafe930f118e02a508c2a3eb19',
        'FL-041'=>'7a390c94e5c9e91cfa3fa997724b8fde7c48fb57b758a83ad81c6d3c17be5158',
        'FL-042'=>'f4fb17404acd583df5c6ab09f55a18cd075232bfacfcaa8e99919e49a2e66f9b',
        'FL-043'=>'22c4b6c2f9e6d97d748c1175e90d7434e0143d90837378c7ed332caaff2a4417',
        'FL-044'=>'d277a877e0100f7f23f6653d3cde1f57c033b68152c83b2870ec5547675d72e0',
        'FL-045'=>'77dd5c1199f9198863570c9a5fd2807b4e0353b67675f7a3ab6062126832de90',
        'FL-046'=>'d07c5307e4e6ba1923dbbe0efd5aaec1c9c7394638aaceacf4b2b4ed21607f73',
        'FL-047'=>'778eb606f7abbb4565c995dc12fd38d3b0f320cc7899dc422bd22a80cf937f96',
        'FL-048'=>'f3e84dd4033f15b4118edc2e15cf7e7651d746cf24097ebbd68a39e8e4c47716',
        'FL-049'=>'81d583033dae499b0c57fde96719deaae19a3d906c73856c7d01f8d24616d0b6',
        'FL-050'=>'dd88dc7ff741f4f824d64c46c3e649540235d10ec2640036ac3a8b1bca17816a',
        'FL-051'=>'4ee65d18840e1bd26a140c4888f42ef174d521a7ec14edd160e1830814b7b813',
        'FL-052'=>'2845ece90effad6687298e1352d45d6d34a86a709e280f7847092a387187be1a',
        'FL-053'=>'1b5c61fd2c91ba105bb92b79f17dcb04d4e8e1528df7c2abd3e4d5ceac28c5ee',
        'FL-054'=>'9e28a0cd513dcf4c436d8dd89b08d97ffcdc5c7267c8618e32a111c10339c19c',
        'FL-055'=>'fa26ec98d54427fc7c8fcda955497f95058d56c45c0d2236c715ab35bf5f9971',
        'FL-056'=>'93ed5a4ca50ec6d47b66eb25144a3cb0e9ca87a74baff6cad904e5f30edc9c03',
        'FL-057'=>'a7f9923d96a233f8aeaeec1c34841593d2c79f51e8a36c3216c34833e848b1f7',
        'FL-058'=>'4305474bfab279b46c444dbcc2b86f7954c5cc7a0b9484dd71af0e8a2d158855',
        'FL-059'=>'125519c170669b3b337ab138d23ab2edaab7a3f4a7023a887d06b5089b8142b4',
        'FL-060'=>'7daee7d7739674103060e6676e57ca7dcb78f2502c53cf0c476d8f9a30994247',
        'FL-061'=>'bade40cb6ff715f6b9f75d6121db478902d0d16cc1583ad0d4708cc908522334',
        'FL-062'=>'a6eb45d51621ac6017e11a0477ff11ffc3b6eb9e2ce40c6440298295912a6d09',
        'FL-063'=>'fafa420e5e023dbb2d25417ead61f6ae948880121804d2264c2925b007def3fc',
        'FL-064'=>'a39ddcf614d9de3778a5a922ce9f59cd5e8505c2cfd29fc64ee616c803056acd',
        'FL-065'=>'679d2100a903871fc14d3b8a74a3545d3b9c9f443ed2d9df3a88a2c655b0007e',
        'FL-066'=>'fbcd497e355c13e3caf08f250f51b467cb669d84ce0c127b9f2109533e490bcb',
        'FL-067'=>'8810f95a1b66621db3e4432ce631dc8024bdcfee505b55a59467dd223b261c02',
        'FL-068'=>'727affde940b5b2ab778b409a9aa940f4978e36c8e793514d2acd263e9af9e7e',
        'FL-069'=>'badce58e70fb52c3d6bcaf2d352657fa9f6deeb06332e3b4a9a2cbdf60026f4a',
        'FL-070'=>'398cc9959714ce1b02d566be462b0b6145c9323c5cf9b778da0ca00ba2e418d6',
        'FL-071'=>'389579dd31a66887cf833ef290744637f8cb5922fddb8ae1c149aa3977ba226c',
        'FL-072'=>'d53ee4cd2cec730c5dc40cf891a075a2510531e9fd9f89d54ed563c290d5482d',
        'FL-073'=>'16a248583e6abf3a1d15b0ba305be8b6a9b1a82a17e79e3d0604e0ce610dee65',
        'FL-074'=>'b7b5755d184dbe01495af636f04a73529787a1935364bf8c900a3394f9951ce2',
        'FL-075'=>'7ec84a1e99c3142115afb4f8842380c4bee5fbd18b5ee51a92de33bc95fb86d1',
        'FL-076'=>'715209fe4024bdf030e3c4ee2e10224345f4ac991eec4dc50d54bb93dc645727',
        'FL-077'=>'6d645e5b9699ff14b301400b3f4876ef9b7c99511810dee1a3f3445fe5c49142',
        'FL-078'=>'ab02b07a5a50f1c6f81a27a4490757c025040538aec286e044026ce58f07a066',
        'FL-079'=>'d37a9f9a7c76a9d64a7e98a6c2c56b3eadffd28850754cd6b584664086de3358',
        'FL-080'=>'9e06d60259d682153a81855c31ef43b1958063547c40e33c5de584b32c32dd55',
        'FL-081'=>'65f105716a8e36a3595bf0de2c49b9f9b44535dfe6538f55a5d5b3c8ca14113a',
        'FL-082'=>'6c5669d74cca8db45201e05fb87c2a87c9a723b3ea4066b2bbe31648f303ac37',
        'FL-083'=>'ff1547cf89fe01decc7cd4ee64eff1e2a25826c6a32b7d94429aabdec1d1f557',
        'FL-084'=>'8a576d72b47c6bbaf611eb2cb0c7316ba5495869b9849aa8832c1d5f2b0bf6c6',
        'FL-085'=>'56662628ca635b76f413336b38fd04483839c8ffabd186d07733232b3bb33302',
        'FL-086'=>'b0ffa6a24d56972ff9db0337a02aa81b604803c144ded8b248a6be2404015f76',
        'FL-087'=>'dadd4e1f36a56a5dcfb4cd29018ec639c006b41d8372bbdf4471755e8f7ec543',
        'FL-088'=>'2f18b26ae438261e0fdabef5b0d893e9dfe6065cf143560f72d60c6e8403ef2b',
        'FL-089'=>'550275257dfe8313d078be62c7b8aab8f3adfcff409b992b821bbdcf7e2dd5f7',
        'FL-090'=>'c0437bb2ab48fdeea8051c79c1877acf14a7c611b212ee1e8d74c496c0d68626',
        'FL-091'=>'7a3dcb6203120a874ace40371021e2bb7c1363bf7fb924ea0675bfe165b5486a',
        'FL-092'=>'b60b61688cde2c18349b6d403b1a19f73bb19e21440c98f8f0efa6c538d16012',
        'FL-093'=>'97d7051ccef7d1936dc3665a13497ae606161951dab20301687e025aaf8363b0',
        'FL-094'=>'47ac7d23a5191b5973e3df1e19ea604211c71706a12d566886f6c047981289dc',
        'FL-097'=>'c7c2afaa3e75d50924abd1dc8c6593b2e53dea3510c29b61fad24749a591b000',
        'FL-098'=>'2797525eb672ec6293325fbb294588470ab7d9a6d8bc036e0a5b3b94f7a79004',
        'FL-099'=>'63a6b6ea7183f75c9f989b4190fccf5e7ddba0ce744ebef330bf5556904974a0',
        'FL-100'=>'3b2c475b0adc51c1380b41646b2a266ac78bb8992df297764633204948e442cc',
        'FL-101'=>'9f3d6c68c140f4804231af592b127e3c28294ebd3b414069630c16db88092cf4',
        'FL-102'=>'05c741c9294d200c7085d3708a0fb42e5178356ff105041a8400b1942b17758a',
        'FL-103'=>'1fd685c1bafa16365cd48971ec7c4295e574e775cf3ac903018f71e92ead1e57',
        'FL-104'=>'84741e4f675b2fc13027e12d902176acb37b6c428a9ee708524f7e93cf46e5cf',
        'FL-105'=>'6a49488865de9e08e85e783ab83e392625261ecc9024366b7792ab44bc649d22',
        'FL-106'=>'7ab53def839a13db1eec16c76fce11acbf31bc27074eecaf5ba83b54ae293e4e',
        'FL-107'=>'51b681fbb50c15100abc51edb41d5e34fc680efa1686ac7c6080ccf85e3047d3',
        'FL-108'=>'d26fa775b570f99c6641a652d5a2059b8d61a0fb7934ad3c34976bc3a3146bdc',
        'FL-109'=>'19eb203eaac3d8819e729632fddbaa1dd94061ead9ac05273b52a9f5fd03aaa3',
        'FL-110'=>'4e9a07e6f68748b68b448ad9042c814591001179ec52445e071c41a48fe3bfae',
        'FL-111'=>'a727578784f5c936abe0f9d81195050c8e32f3d7c2ef66237ac980725fda49f4',
        'FL-112'=>'1385d95102dc0ddd855ba984137d165e236249163ef2469d090f4b3633988992',
        'FL-113'=>'3a1447bc6b26ea2709ef6ea2769f2e1ae85c1250cd3c49a5417edeed67f8e06c',
        'FL-114'=>'b5cf519a5e144f963c7a41f2da79014326ac553f778949d0c32adac906bb4a33',
        'FL-115'=>'b3fa0dac3456358e932cf9f18d09dd399c29d0f53fb47205a2ea506b43e0c392',
        'FL-116'=>'11495d652bdbcd9f49ebfbbbb632b30c312acf6c9da7b72cd79c9b194a2d5878',
        'FL-117'=>'b6235ff902df75b7322e8fc9380ac4cd0860fc026a80cff036aca05abac89201',
        'FL-118'=>'a4c1202450a5a0f1bc2e6a9444e3c26165b1121fa2bc5da1b1ff55e6d572c889',
        'FL-119'=>'cae108370434990a6a2f1ab0c8b0e265cd138e16bb94d9b30b5b8c149eb9bca3',
        'FL-120'=>'9aa34897f147292a08fb1906a9a9f8c6d2a1c773347b9eb29c7923261668d1c9',
        'FL-121'=>'e1c1a7800e95e36269389bd5841328eb25058235e4b1ab5570a5011273289630',
        'FL-122'=>'a66f1a912e960828e46b43bd3c398190cd468c178ce154893c5ed82ccd846b25',
        'FL-123'=>'aec434ff6c960a755881e7d2d4b55543f413cb7999fc16c27f7a78f52a1eb959',
        'FL-124'=>'c6730967ba89959f61c3cc87fa1ed4a14285bb016242e9c3d51f3a297c3c0bf9',
        'FL-125'=>'651548bcca2febc9058be45edb92a05a9d26d10897f41015b710132ba32068c3',
        'FL-126'=>'a92dfc8ca8fcfcedd5ddaf446b959480c09619891dab9b527edb9c86254d6348',
        'FL-127'=>'293dcb5b2ca9fbce4e08d451b1a0696394d4ecf94b0996ddf5d72717c9cfc886',
        'FL-128'=>'9fb395e5e74bc6676b1f6be9735273726372a299ed5bb1d9ffdc2b7a7b7ba882',
        'FL-129'=>'a2ed600312c58b22f0ce1c490cc5926caaa352616e119c99261ce6de24bfe935',
        'FL-130'=>'5370e47380ce50a1b2d0a73942c4d15342d756af4e9e7e03ccc363c2f672f237',
        'FL-131'=>'8f3768a7646de001b199a694d31e4b38ec7c8cd5671432e021988523dd0a0759',
        'FL-132'=>'8f752eb6d3028f83f521d8a35f8b214edba52a588473472f492b8a5118152731',
        'FL-134'=>'61a7fdeeb597807ac35e1e7cbf572565c738d12b12b5598d5c341300e3625c44',
        'FL-135'=>'d57df3a91cce98bfdeb8a7ccd483857eb28ad0f9da728497b14e912c608808aa',
        'FL-136'=>'eb7d7c72676dc2fe97768aa5dc3ecc9a945a89572154a97359fead03db352359',
        'FL-137'=>'682fdec0786a6bcaaa43c1b63a0b4df252aaaba1bf02c7cb5d82f8b965972f9f',
        'FL-138'=>'8343e37fe0f385c3c993129abe1a3774636a3182f5a0049bc402412810b1caca',
        'FL-139'=>'7a907161a4a994358cd7afca04bd9ad828ec74aee009a9958c1172a8672babbf',
        'FL-140'=>'32fd5f2bb99054e5b14002b81993bf8b71eb0dadf211d24bc4933f4cc5dc118b',
        'FL-141'=>'e6635ac4a89021b4b76b3dcc1a46a3387f31668ba44b80c861e258e2a44b8d09',
        'FL-142'=>'06168a973e119d7a52bcc1b357f7c530859a314b41c8c4d7c3dbf6bbfc6f11db',
        'FL-143'=>'3ca20edc865e3ba467f982e6abe04a8b727383cdca7e8cbb42faeed7bf88b9e7',
        'FL-144'=>'88233dbcacb91f77ea45c1c027c78a27ebbceea6a57ee1953a61dc6d80cc371e',
        'FL-145'=>'0af80c3a1c3b74dcbcc9f8d8495160ddcbf5b9168ae2ac1931146a7af97a3031',
        'FL-146'=>'315d532a866f406ef037141f4baf30e90ba783853540cadefbf04aa9fb2a3460',
        'FL-147'=>'06db64a0b099fa6eef19190031de13629d20a400e1659ab3e4cc946e7de5d88a',
        'FL-148'=>'efbff18a6a356124e1ffdd7474fbc545498c22d96b3c4b15deed94968721bac6',
        'FL-149'=>'9451584f09e087daeaafac39bbcda870d56c054da3c1ec550792b64c3ce651b5',
        'FL-150'=>'46a637711bafdba0d7afa87fc9b60cbf71fea107cb598d1dfb3ba621a32512e0',
        'FL-151'=>'8f312bc56864d0e088763c0b03f7764822dfd8b262ecf8a4b7e0e0fcb036748f',
        'FL-152'=>'c823805c7dd604eea0993a65349ad1c63c1ae3b022a3a5396dbc62e72f8e1f46',
        'FL-153'=>'cb1bae2188cc2ac9106f4faa5ed52d5775d71b2a058fb667cbbb240448bd3ccf',
        'FL-154'=>'4e3d38fe7d934e2fb8fe29f8d3bf2cfad08dcda3b773f355a3c65b9ad612a67c',
        'FL-155'=>'66493ccbde011f1b72dd73388171c3aee6a3bb4bf5a7deed02b626cb3061b576',
        'FL-156'=>'011cdab14163f3edcb62206f50e95ce221d13cefac02e52920c13a3bb6e37778',
        'FL-157'=>'f2ce8948a3502eedfd961d443920eb72aa002e84c009789c57b0874555d74872',
        'FL-158'=>'93bb7b13275af6075b53e2d5282b1b2c694915cba287bb6abe1b96299f19aec0',
        'FL-159'=>'ff9ca7af6e5b512f2710eb4b1c94d60023c669557c55df05e29a898712bebfce',
        'FL-160'=>'158321ddc28a9aac12d6f258d8f2afbca1e96323e0ba536624d39fe1fd5e5be9',
        'FL-161'=>'c4956a9bc42f3ac2638dfb5a111ae2ec61ed17470d2b6aa9a976d9ea75c93468',
        'FL-162'=>'bf46842d4e82ec3682634b349a2edd46af4f060c73d689fc51a4f6eee404f119',
        'FL-163'=>'b57bf68a4c6251ae14bc73162f4cc702cd8c1382843ba68c3573dc355657474f',
        'FL-164'=>'589f305f14276c111760d42ac23fe1520837674a55e26ee535c615a6a52e870c',
        'FL-165'=>'64bd1dd3528cfc3acb62258e22cbd67cb559ecbfa2b482f157093b10a47caf68',
        'FL-166'=>'3ea6668d8cd280fa04c86d3e0b1ad2168a583b0376dd6d20c8fdb823bf4bc1f2',
        'FL-167'=>'001103edcdf076d880a06c378c946a0eb2274cbc2eca0062be92d83ac25312d0',
        'FL-168'=>'4cca257c3d92baea951e4f7f382cfb942f37a1b5204b3995cb89f67f2590e6b4',
        'FL-169'=>'99308fa75adce0cb99101612eda9555e220a84002698a0b906e8b7afdea22369',
        'FL-170'=>'83fdbf3107398850049a8ee8017a86cb3bd017f175bdef75a6729eaaaab8d2de',
        'FL-171'=>'05a76da1f374fb692573cd414b0205d622ea298dcc426584a1923c40b62197e7',
        'FL-172'=>'ff6aabe30852fce92039b2b8b6e8a3a349429aa1628d20c95dde14e4c0c0e00e',
        'FL-173'=>'05f86baf16cc1eedaeb871fc7d54304a9360edb0a696a7601b0c3aef7ab1a174',
        'FL-174'=>'d129837ec15e853b49c65c0eddb80cfbf0095ae16701f313100d23e6d1f28263',
        'FL-175'=>'f0fb9cbc71b8cca1373e23faee584cf6fd21f07e8add83d96b3ba14399df5732',
        'FL-176'=>'9313399877d45e58c8545b9e9999497ac3edc2a7b88f322f92a8f58e910a38be',
        'FL-177'=>'c2aaee29ab566d0d067d20829300dd31e9cae4b34dab7c753363fa79f3161504',
        'FL-178'=>'b87d653b60c5f5bf212e5a878558bcd180669b412ce1fc6a6cadbf839f223b9f',
        'FL-179'=>'6a0d0eb90fb834d80465cd88788cfe9306c2d668fab1a5da23708ebce7b488c1',
        'FL-180'=>'02beec096c8e7f1354aff9f950d5f4ddab940143a3b7a6139e450a98fdd577e7',
        'FL-182'=>'6c3ae033edb9608d0b60ca3f5cf8e689456b92e4907d65e16a8d7571c94b4947',
        'FL-183'=>'5bd18c88a22d22bf130d3dfd37f804308d9c8d8bb885e61aea6e5c25ec413dd8',
        'FL-184'=>'42b98ab82ab16d04ef69bcc43e71b7b6468acbc7c230ca6e53a1286b610c1121',
        'FL-185'=>'a14822bfc4469305f67967fe507f11efb3310c6b3744e3e59214dc0127dd3c83',
        'FL-186'=>'5e5c9a2fc75501baad7536df77ac0b8a4ef5f33c3255e7dd969a69349d90978b',
        'FL-187'=>'2a80876219f4d7e3e17bb837537ea055e2ab1b6c33889fcb298528639e6be846',
        'FL-188'=>'0c32be84c512d7d6e354b44bd438ed6cb22ebe46b0e844b5628816627d794c8c',
        'FL-189'=>'13045f5d5f004557d3840fc40986f913c0bffd3a7aa95b7b66ec607cb4112446',
        'FL-190'=>'681b8e8bad830203c963db4792bf14d9b63a2a1e7731d17b7b4b6d5b554c7dd5',
        'FL-191'=>'eade61808505ba489f414b692c423c5b07abaa99a22a6dd5fa88cc16d11c2d2f',
        'FL-192'=>'54accbd2f785409f9f8dfdcc168bb83042c56d875191fbcb2bc606406b3efe5e',
        'FL-193'=>'ea625007c0a9c866c8ad05a9846a03f03f3fe530629da828e9b5b421347308e1',
        'FL-194'=>'cee332e4c8fdea87f13a4093e21db9d0b4a2c0587f6d1b4b572a89a2d2b4682f',
        'FL-195'=>'f622380b8327d4325c38f76a0d6f1731df60d15edc057b9c94c3e045de4ca2e8',
        'FL-196'=>'077c4ae98a18cfbe2895de78af2a2241b1a2bf1f110ff1d32fbe932de02b9a57',
        'FL-197'=>'b7813fbc3be71b4795ed8325e011dfce4b0f624a0ebb1f05637add507733225a',
        'FL-198'=>'e05454fa6ee97dbab27bc3b3249bdec8d14f21dcf6345115ed3409fa69c501b5',
        'FL-199'=>'f7cffd11dde6a9b020ffe6aa0346fdb478d0f1714aa1704d12ce5c011acb709d',
        'FL-200'=>'8da8fab71c7a6f3e76c16fc7fc2b0bffb265f6b5b3eeed06339234e533d1054f',
        'FL-201'=>'47f99fa9aac7ac6ab5ac4b38c679154d5eef033d6e1093c43a80b51ff32b5bc1',
        'FL-202'=>'d5f942607e0f718d2d08c1bc48253da6eb8c9686c05a8bff9559aa99f6ee0af7',
        'FL-203'=>'d3d0ab2fb12af4e215b199d26aa972199555424914c49bf0829e0ba776703b71',
        'FL-204'=>'9bcab371386bff002359bead550ec864c22c3db58b9dc49081ab786d492ded5d',
        'FL-205'=>'53747cbd97c5c76d62e373d29c34c47a40896e66123b5dd134d4b94adf4d9625',
        'FL-206'=>'3fef8c12f7f2a22f73458cf9b168a1d687b532b8c91b0d58dbf202c9b1fa0148',
        'FL-207'=>'095cba703379b8fe4be1db4c9af528ae79751da30ebff8c9796fe63881fec036',
        'FL-208'=>'e05a92a0522ef867cb20f7cbabe70791f8b6765934c00d5dbf6a1df2ba467b69',
        'FL-209'=>'ec8ad8e9d0f98744c3f805343e703339f6c270715704beca5e72efb2cc9c9919',
        'FL-210'=>'8ddae0dd016796ca63254bd852fdeb07ffcd85d42ef8485f23ceb9cba76fdffa',
        'FL-211'=>'28d76414c13998cbb978133b254b72b0b93a69441da77b5ed245f253ce6ad61f',
        'FL-212'=>'0fe1c093a36b44e7c67bec1d3c45f03ca7237ed327e170ef6c1e3001c7cee526',
        'FL-213'=>'40623c150557987ca3f4925754179cddfe453dc1c8714ea44d9efea6148b6e18',
        'FL-214'=>'cd9f8e804f76973126ce6040db8365b9c33079291e4ab67784e2134ff1511a02',
        'FL-215'=>'1e0da0f2e20c4f33a91cee02f76af6332591735b81d48da60017032ebb4836cb',
        'FL-216'=>'40608f656c6dbe24ac3cd96640ae049e79dea7f21d024bde96c6a98c0a2d935e',
        'FL-218'=>'2a1b18eb276e0f5be4dd29e4e482d838d93b7c14d1a0883980ca530ea297dfd9',
        'FL-219'=>'05e174a927d84d87453d1b13236c00ffe77f2af251b45fda0c43ac5f54a84708',
        'FL-220'=>'58b58d111bbc0fc7ccf5d5e0629cd7ef4243bb128c88af64b642e7adcb7c2bc4',
        'FL-221'=>'05b47642071af41496fcbef13561960c4b99c160589dd4a0caeb2470651663c8',
        'FL-222'=>'228e76c4bbe9710c2087382878d8c816d613a2bfd283799d34e815cd1fc274af',
        'FL-223'=>'b1c8afc199d8bd151cc4d6b9ca9f7fc47743e1c586df7e8ea62182517960f141',
        'FL-224'=>'44414df9d80b78314fb370f2312c0b936c45984fd85b485eb7f5b9c19de30bc0',
        'FL-225'=>'a0e333dbc18254fd2daa484d81e11720333ffa647934aefaf0a4ec2ba75e6bca',
        'FL-226'=>'bd1a6257d7b43606f6014c01d78bf7512976437665ff5a61f277945e6582aed4',
        'FL-227'=>'e56567a75d1405352b89eb25a9fc85e6b0d97960dc034e6a315f64396f59eb8b',
        'FL-228'=>'94d775943c072164e272eee20fa5aecf4291aaa3b41514cc6dd1f78731d1ddd5',
        'FL-229'=>'9ea46fb9fbeba630ad536b32127330bfeb5a92435abb4947c0d24251afd82792',
        'FL-230'=>'cc3a59cd3fdd7ba83f119943cdde8ebaf95b3f7ca6ea07b86dad08b232319ef5',
        'FL-231'=>'602f0069b5a127a31c684b79e4d5d54dc6220c6d2cf9416892b8fa67a4bbf80b',
        'FL-232'=>'95b6849a87fb1aa4d9b9b11bfca03eb3d97117db23fc7db203a422ccf20ab88a',
        'FL-233'=>'0fb74ab3440e2b1042fd979b04b2fb3ad7fcc6883c5cd461de1339b71626b06f',
        'FL-234'=>'efefd01e883522f4b36964de87356aace7947ffd93fba8731cfe6620dbcb92f0',
        'FL-235'=>'17512f63f5a5aa8625e21d8bfc3ff63078e0292af2d7547496019b6235ebbee2',
        'FL-236'=>'c04d447ae4977ca0241559f9d508c83828929b96b6c27e9eb621321c4cb62779',
        'FL-237'=>'e748647b2d6a5918a52dfb960d05dddb014b3135eea18101ab1b8ed96942d0e0',
        'FL-238'=>'1c0120ec0d5ad761498aabd707485578d1739e7eb6804c59c87f2655d88d0e70',
        'FL-239'=>'186764a388726ba06e535d85bf19984495a0c5a7ca79ff6a1fbb9514a5f60c3d',
        'FL-240'=>'8918e4558ef364a9cb2e9d8cadad2adc2e49c0c1e17838a224e568473792e50c',
        'FL-241'=>'16f077e83ef9c8f23ea9ef232befbc00feea2050fb51cb26ccf8ac2d90a44735',
        'FL-242'=>'0789ff925e72aa674b314475edc78bb99d1f0e16a9eb1a50b8360e7e36695446',
        'FL-243'=>'435278cb3f0da4b92fd3c0017317abc67e77ab5d4817c79d34e7cd9e4675fd8e',
        'FL-244'=>'5c6f95f7736381f2a5b629b272a7ed8702f3453fd33a0bef600de402456306d7',
        'FL-245'=>'9204064b9fe39d9fe6b5932d840a202c502c82aa216a4eba96959cd4ed5f9be7',
        'FL-246'=>'8d8c04275840a22889171270c83f28fb76dfc701654cd984fbeb963a953daa55',
        'FL-247'=>'de4ca616f27f7d326b487f35828578cf5944c7ef0b0cac9b5a11039f4b0e4d1c',
        'FL-248'=>'149cc8b07e0de9beec9cee6108f20d368fdf0c2d32c5445e9ae3c0d29d502774',
        'FL-249'=>'a726616352e80df930dc989f8a1644458dbbe599ac9a4cc4a1ee865940ab5744',
        'FL-250'=>'ae4689adbfe65c26f4145797c413d61381c369bad0fe9bdcc6726954631e0d05',
    ];

    public function __construct(protected NativeAppService $native) {}

    /** Shared preflight for reviewed local readers. No project access until grants are checked. */
    protected function verifyContext(string $id,string $operation,array $context,array $selected,array $excluded=[]): array
    {
        $entry=RouteCatalogue::entry($id);
        PolicyFailure::check(($context['route']??null)===$id && !NativeAppService::hasSandboxRootOverrides());
        PolicyFailure::check(in_array($operation,['propose','review','lookup'],true),'operation_not_permitted');
        RoutePolicy::authorizeRead($entry,$operation,$context);
        $fields=array_values(array_diff($entry['fields'],$excluded));
        PolicyFailure::check($fields!==[] && $selected===$fields && $selected===($context['permitted_fields']??null),'fields_required',422);
        foreach (['source','destination'] as $side) {
            $this->assertPack($context[$side.'_install'],$entry[$side],$context[$side.'_project']??'', $context[$side.'_pack']??'', $id);
        }
        PolicyFailure::check(is_string($context['record']??null) && $context['record']!==''
            && is_int($context['version']??null) && $context['version']>0,'stale_record',409);
        return $entry;
    }

    private function assertPack(string $app,string $code,string $project,string $claimed,string $route): void
    {
        PolicyFailure::check($claimed===$code && isset(self::BACKENDS[$code]) && $project!==''
            && $this->native->projectKey($app)===$project && $this->native->databaseAppId($app)===$app
            && $this->native->hasManagedDatabase($app),'instance_changed',409);
        $files=$this->native->project($app)['files'] ?? [];
        $backend=array_filter($files,static fn($k)=>str_starts_with($k,'backend/'),ARRAY_FILTER_USE_KEY);
        ksort($backend);
        $manifest=$this->native->installedManifest($app);
        [$version,$schema]=match($code) {
            'FL-001','FL-149','FL-188','FL-210','FL-219'=>['1.1.0',3],
            'FL-151'=>['1.1.1',3],
            default=>['1.0.0',2],
        };
        // The maintenance and conference patch releases only changed the UI.
        if (($manifest['version']??null)==='1.0.1' && (
            ($code==='FL-052' && in_array($route,['C027','C051','C086','C177','C332','C334'],true))
            || ($code==='FL-195' && in_array($route,['C246','C419'],true)))) $version='1.0.1';
        PolicyFailure::check(($manifest['version']??null)===$version && ($manifest['backend']['entry']??null)==='backend/index.php'
            && ($manifest['databases'][0]['schemaVersion']??null)===$schema
            && self::BACKENDS[$code]===hash('sha256',json_encode($backend,JSON_THROW_ON_ERROR)),'unreviewed_backend',409);
    }

    protected function snapshot(string $app,callable $read): array
    {
        return $this->native->withDatabase($app,static function(PDO $db) use ($read) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try { return $read($db); }
            finally { $db->rollBack(); }
        },requirePrimary:true);
    }

    protected static function one(PDO $db,string $sql,array $args,string $error='stale_record'): array
    {
        $q=$db->prepare($sql);
        $q->execute($args);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        PolicyFailure::check(is_array($row) && $q->fetch()===false,$error,409);
        return $row;
    }

    protected static function mapping(array $c,string $key): array
    {
        $m=$c['local'][$key]??null;
        PolicyFailure::check(is_array($m) && is_string($m['value']??null) && $m['value']!==''
            && ($m['authority']??null)===$c['destination_install'] && is_int($m['revision']??null)
            && $m['revision']>0 && ($c['local_revisions'][$key]??null)===$m['revision'],'missing_mapping',409);
        return $m;
    }

    protected static function alias(array $c,string $key,string $subject): string
    {
        $binding=$c['alias_bindings'][$key]??null;
        PolicyFailure::check(is_array($binding) && ($binding['subject']??null)===$subject && is_string($binding['value']??null));
        return $binding['value'];
    }

    protected static function clock(string $date,string $time,array $c): DateTimeImmutable
    {
        PolicyFailure::check(in_array($c['zone']??null,DateTimeZone::listIdentifiers(),true),'invalid_instant',409);
        $zone=new DateTimeZone($c['zone']);
        $stamp=$date.' '.$time;
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$stamp,$zone);
        PolicyFailure::check($parsed && $parsed->format('Y-m-d H:i')===$stamp,'invalid_instant',409);
        // An ambiguous wall time needs a source-specified offset, which these legacy packs cannot supply.
        $t=$parsed->getTimestamp();
        foreach ($zone->getTransitions($t-86400,$t+86400) ?: [] as $transition) {
            $other=$t+$parsed->getOffset()-$transition['offset'];
            PolicyFailure::check($t===$other || $parsed->setTimestamp($other)->format('Y-m-d H:i')!==$stamp,'ambiguous_time',409);
        }
        return $parsed;
    }

    protected static function instant(DateTimeImmutable $dt): array
    {
        return ['value'=>$dt->format('Y-m-d\TH:i:sP'),'zone'=>$dt->getTimezone()->getName()];
    }
}
