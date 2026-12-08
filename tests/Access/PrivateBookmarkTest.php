<?php
/**
 * EGroupware Bookmarks: another user's private bookmark
 *
 * @link https://www.egroupware.org
 * @package bookmarks
 * @license http://opensource.org/licenses/gpl-license.php GPL - GNU General Public License
 */

namespace EGroupware\Bookmarks\Access;

require_once __DIR__.'/../../../api/tests/LoggedInTest.php';
require_once __DIR__.'/../../../api/tests/AclFixtureTrait.php';

use EGroupware\Api;
use EGroupware\Api\AclFixtureTrait;
use EGroupware\Api\LoggedInTest;

/**
 * A user without a bookmarks grant gets neither the name (link title) of another user's private bookmark, nor a
 * redirect to its URL, and following the redirect link does not count a visit.
 *
 * Owner and actor are fresh accounts in a test group only, with bookmarks run rights. The bookmark row is removed
 * in tearDown(), the accounts are deleted afterwards.
 *
 * bookmarks_ui::redirect() exits after sending the Location header, so it runs in a separate PHP process logged in
 * as the user; its outcome is read from the visit counter in the database.
 */
class PrivateBookmarkTest extends LoggedInTest
{
	use AclFixtureTrait;

	const APP = 'bookmarks';

	/** @var int[] bookmarks to remove */
	protected $ids = [];

	protected function tearDown() : void
	{
		try
		{
			$db = $GLOBALS['egw']->db;
			foreach($this->ids as $id)
			{
				$db->delete('egw_bookmarks', ['bm_id' => $id], __LINE__, __FILE__, self::APP);
				$db->delete('egw_history_log', ['history_appname' => self::APP, 'history_record_id' => $id], __LINE__, __FILE__);
				Api\Link::unlink(0, self::APP, $id, '', '', '', false);
			}
			$this->ids = [];
		}
		finally
		{
			$this->restoreAclFixtures();
			parent::tearDown();
		}
	}

	/**
	 * Owner and actor (no grant), and a private bookmark of the owner
	 *
	 * @return array [owner, actor, bookmark id, name]
	 */
	protected function fixture() : array
	{
		$owner = $this->createTestAccount();
		$actor = $this->createTestAccount();
		$group = $this->createTestGroup([$owner, $actor]);
		$this->isolateTestAccount($owner, [$group], [self::APP]);
		$this->isolateTestAccount($actor, [$group], [self::APP]);

		$tag = 'acltest_'.bin2hex(random_bytes(3));
		$name = "$tag private bookmark";
		$db = $GLOBALS['egw']->db;
		$db->insert('egw_bookmarks', ['bm_owner' => $owner, 'bm_access' => 'private',
			'bm_url' => "https://$tag.example.invalid/secret", 'bm_name' => $name, 'bm_desc' => $tag,
			'bm_category' => 0, 'bm_rating' => 0, 'bm_info' => time().',0,0', 'bm_visits' => 0],
			false, __LINE__, __FILE__, self::APP);
		$id = $this->ids[] = (int)$db->get_last_insert_id('egw_bookmarks', 'bm_id');
		$this->assertNotEmpty($id, 'could not create the bookmark');
		return [$owner, $actor, $id, $name];
	}

	protected function visits(int $id) : int
	{
		return (int)$GLOBALS['egw']->db->select('egw_bookmarks', 'bm_visits', ['bm_id' => $id],
			__LINE__, __FILE__, false, '', self::APP)->fetchColumn();
	}

	/**
	 * Follow the redirect link of a bookmark as a test account, in a separate PHP process
	 *
	 * @return string output of the process: "refused" for NoPermission, the error of any other exception
	 */
	protected function redirectAs(int $account_id, int $bm_id) : string
	{
		['lid' => $lid, 'password' => $password] = $this->testAccountLogin($account_id);
		$script = '<?php
require_once '.var_export(EGW_SERVER_ROOT.'/doc/phpunit_bootstrap.php', true).';
require_once '.var_export(EGW_SERVER_ROOT.'/api/tests/LoggedInTest.php', true).';
EGroupware\Api\LoggedInTest::load_egw('.var_export($lid, true).', '.var_export($password, true).');
if ((int)$GLOBALS["egw_info"]["user"]["account_id"] !== '.$account_id.') { echo "login failed"; exit; }
// end the session also when redirect() exits
$session = $GLOBALS["egw"]->session;
register_shutdown_function(function() use ($session) { try { $session->destroy($session->sessionid, $session->kp3); } catch (Throwable $e) {} });
$_GET["bm_id"] = '.$bm_id.';
try { (new bookmarks_ui())->redirect(); echo "returned"; }
catch (EGroupware\Api\Exception\NoPermission $e) { echo "refused"; }
catch (Throwable $e) { echo get_class($e).": ".$e->getMessage(); }
';
		$file = tempnam(sys_get_temp_dir(), 'egw_bookmarks_redirect_');
		file_put_contents($file, $script);
		try
		{
			$process = proc_open([PHP_BINARY, '-f', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
			$this->assertIsResource($process, 'could not start the PHP process');
			$output = stream_get_contents($pipes[1]);
			fclose($pipes[1]);
			fclose($pipes[2]);
			proc_close($process);
		}
		finally
		{
			@unlink($file);
		}
		return trim($output);
	}

	public function testLinkTitleOfAnotherUsersPrivateBookmarkIsEmpty()
	{
		[, $actor, $id] = $this->fixture();

		$title = $this->asTestAccount($actor, fn() => Api\Link::title(self::APP, $id));

		$this->assertEmpty($title, "another user's private bookmark must have no link title");
	}

	public function testOwnerGetsLinkTitle()
	{
		[$owner, , $id, $name] = $this->fixture();

		$this->assertSame($name, $this->asTestAccount($owner, fn() => Api\Link::title(self::APP, $id)));
	}

	public function testRedirectToAnotherUsersPrivateBookmarkIsRefused()
	{
		[, $actor, $id] = $this->fixture();

		$this->assertSame('refused', $this->redirectAs($actor, $id), 'the redirect must throw NoPermission');
		$this->assertSame(0, $this->visits($id), 'no visit must be counted');
	}

	public function testOwnerRedirectCountsVisit()
	{
		[$owner, , $id] = $this->fixture();

		// a redirect sends the Location header and exits: no output of the script itself
		$this->assertSame('', $this->redirectAs($owner, $id));
		$this->assertSame(1, $this->visits($id), 'the visit must be counted');
	}
}
